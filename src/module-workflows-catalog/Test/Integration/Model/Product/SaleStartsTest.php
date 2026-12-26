<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Test\Integration\Model\Product;

use Magento\Catalog\Api\Data\SpecialPriceInterfaceFactory;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Api\SpecialPriceStorageInterface;
use Magento\Catalog\Model\Product\Action;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\FlagManager;
use Magento\Framework\ObjectManagerInterface;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\AsyncEvents\Service\AsyncEvent\EventDispatcher;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\WorkflowsCatalog\Model\Product\SaleDetector;
use MageOS\WorkflowsCatalog\Model\Product\SaleStarts;
use MageOS\WorkflowsTriggersCore\Test\Integration\RecordsEvents;
use PHPUnit\Framework\TestCase;

/**
 * "Product Goes on Sale" starts once per product and special price
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class SaleStartsTest extends TestCase
{
    use RecordsEvents;

    private ObjectManagerInterface $objectManager;

    protected function setUp(): void
    {
        $this->objectManager = Bootstrap::getObjectManager();
        $this->recordEvents();
        $this->workflow(SaleStarts::EVENT);
    }

    /**
     * @magentoDataFixture Magento/Catalog/_files/product_simple.php
     */
    public function testSavingASpecialPriceStartsIt(): void
    {
        $this->save('simple', ['special_price' => 5, 'special_to_date' => $this->day('+3 days')]);
        $sales = $this->takeSales();
        $this->assertCount(1, $sales);
        $this->assertSame(
            ['simple', 10.0, 5.0, $this->day('+3 days')],
            [$sales[0]['sku'], $sales[0]['regular_price'], $sales[0]['sale_price'], $sales[0]['sale_until']]
        );

        $this->save('simple', ['name' => 'Still on sale']);
        $this->save('simple', ['special_price' => 4]);
        $this->save('simple', ['special_price' => null]);
        $this->assertSame([], $this->takeSales());

        $this->save('simple', ['special_price' => 5, 'status' => 2]);
        $this->assertSame([], $this->takeSales(), 'Nobody can buy it');
    }

    /**
     * @magentoDataFixture Magento/Catalog/_files/product_simple.php
     */
    public function testASpecialPriceBeginsOnItsDate(): void
    {
        $detector = $this->objectManager->get(SaleDetector::class);
        $detector->execute();
        $this->save('simple', ['special_price' => 5, 'special_from_date' => $this->day('+1 day')]);
        $detector->execute();
        $this->assertSame([], $this->takeSales());

        // The next day
        $id = (int) $this->objectManager->get(ProductRepositoryInterface::class)->get('simple')->getId();
        $resource = $this->objectManager->get(ResourceConnection::class);
        $resource->getConnection()->update(
            $resource->getTableName('catalog_product_entity_datetime'),
            ['value' => $this->day('now') . ' 00:00:00'],
            ['entity_id = ?' => $id, 'value LIKE ?' => $this->day('+1 day') . '%']
        );
        $flags = $this->objectManager->get(FlagManager::class);
        $flags->saveFlag('mageos_workflows_sale_days', array_map(
            fn (): string => $this->day('-1 day'),
            $flags->getFlagData('mageos_workflows_sale_days')
        ));
        $detector->execute();
        $sales = $this->takeSales();
        $this->assertSame([[$id, 5.0]], array_map(
            static fn (array $sale): array => [$sale['entity_id'], $sale['sale_price']],
            $sales
        ));
        $detector->execute();
        $this->assertSame([], $this->takeSales(), 'It looks once a day');
    }

    /**
     * @magentoDataFixture Magento/ConfigurableProduct/_files/product_configurable.php
     */
    public function testVariantsStartItOnceForTheProductCustomersSee(): void
    {
        $this->save('simple_10', ['special_price' => 5]);
        $this->save('simple_20', ['special_price' => 5]);
        $sales = $this->takeSales();
        $this->assertSame(['configurable', 'configurable'], array_column($sales, 'sku'));
        $this->assertSame(['simple_10', 'simple_10,simple_20'], array_column($sales, 'sale_skus'));
        $this->assertArrayNotHasKey('sale_price', $sales[0], 'The other variant is not on sale');
        $this->assertArrayNotHasKey('sale_price', $sales[1], 'Their prices were different');

        foreach ($sales as $sale) {
            $this->objectManager->create(EventDispatcher::class)->dispatch(SaleStarts::EVENT, $sale);
        }
        $resource = $this->objectManager->get(ResourceConnection::class);
        $this->assertCount(1, $resource->getConnection()->fetchCol(
            $resource->getConnection()->select()->from($resource->getTableName('mageos_workflow_execution'))
        ));
    }

    /**
     * @magentoDataFixture Magento/ConfigurableProduct/_files/product_configurable.php
     */
    public function testNothingStartsWithoutAVariantOnSale(): void
    {
        $id = (int) $this->objectManager->get(ProductRepositoryInterface::class)->get('simple_10')->getId();
        // The detector was off while the sale began and ended
        $this->objectManager->get(Action::class)->updateAttributes([$id], [
            'special_price' => 5,
            'special_from_date' => $this->day('-9 days'),
            'special_to_date' => $this->day('-2 days'),
        ], 0);
        $this->takeSales();
        $this->objectManager->get(SaleStarts::class)->publish([$id], 0);

        $this->assertSame([], $this->takeSales());
    }

    /**
     * @magentoDataFixture Magento/Catalog/_files/product_simple.php
     */
    public function testPricesThatAreChangedWithoutSavingCountToo(): void
    {
        $this->workflow('catalog.product.price_changed');
        $id = (int) $this->objectManager->get(ProductRepositoryInterface::class)->get('simple')->getId();
        $this->objectManager->get(Action::class)->updateAttributes(
            [$id],
            ['special_price' => 7, 'special_from_date' => $this->day('-1 day')],
            0
        );
        $this->assertSame([[10.0, 7.0]], $this->takePrices());
        $this->assertSame([7.0], array_column($this->takeSales(), 'sale_price'));

        $price = $this->objectManager->get(SpecialPriceInterfaceFactory::class)->create()
            ->setSku('simple')->setStoreId(0)->setPrice(7)->setPriceFrom($this->day('-1 day') . ' 00:00:00')
            ->setPriceTo(null);
        $storage = $this->objectManager->get(SpecialPriceStorageInterface::class);
        $this->assertSame([], $storage->delete([$price]));
        $this->assertSame([[7.0, 10.0]], $this->takePrices());

        $price->setPrice(6)->setPriceTo($this->day('+9 days') . ' 00:00:00');
        $this->assertSame([], $storage->update([$price]));
        $this->assertSame([[10.0, 6.0]], $this->takePrices());
        $this->assertSame([6.0], array_column($this->takeSales(), 'sale_price'));
    }

    /**
     * @param array<string, mixed> $data
     */
    private function save(string $sku, array $data): void
    {
        $products = $this->objectManager->get(ProductRepositoryInterface::class);
        $products->get($sku, true, 0, true)->addData($data)->save();
    }

    private function day(string $time): string
    {
        $zone = $this->objectManager->get(TimezoneInterface::class)->getConfigTimezone();

        return (new \DateTimeImmutable($time, new \DateTimeZone($zone)))->format('Y-m-d');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function takeSales(): array
    {
        $isSale = static fn (array $event): bool => $event['event'] === SaleStarts::EVENT;
        $sales = array_values(array_filter($this->queue->events, $isSale));
        $this->queue->events = [];

        return $sales;
    }

    /**
     * @return array<int, float[]>
     */
    private function takePrices(): array
    {
        $prices = [];
        foreach ($this->queue->events as $index => $event) {
            if ($event['event'] === 'catalog.product.price_changed') {
                $prices[] = [$event['from_price'], $event['to_price']];
                unset($this->queue->events[$index]);
            }
        }
        return $prices;
    }

    private function workflow(string $event): void
    {
        $workflow = $this->objectManager->create(WorkflowInterface::class);
        $workflow->setName('Test')->setTriggerType(WorkflowInterface::TRIGGER_TYPE_EVENT)->setTriggerRef($event)
            ->setEntityType('catalog_product')->setStatus(WorkflowInterface::STATUS_ENABLED)
            ->setDefinition((string) json_encode(['schema' => 5, 'entry' => 'log', 'steps' => [
                'log' => ['type' => 'action', 'action' => 'flow.log', 'config' => ['message' => 'Hi'], 'next' => null],
            ]]));
        $this->objectManager->get(WorkflowRepositoryInterface::class)->save($workflow);
    }
}

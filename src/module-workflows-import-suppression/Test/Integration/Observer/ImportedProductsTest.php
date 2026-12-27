<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsImportSuppression\Test\Integration\Observer;

use Magento\Catalog\Model\ResourceModel\Product as ProductResource;
use Magento\CatalogImportExport\Model\Import\Product as ImportProduct;
use Magento\Eav\Model\Entity\AbstractEntity;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Event\Observer;
use Magento\Framework\Filesystem;
use Magento\Framework\Model\CallbackPool;
use Magento\ImportExport\Model\Import;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\AsyncEvents\Api\AsyncEventPublisherInterface;
use MageOS\WorkflowsImportSuppression\Observer\ImportedProducts;
use MageOS\WorkflowsTriggersCore\Service\EventPublisher;
use PHPUnit\Framework\TestCase;

/**
 * A real import: one existing product with a new price, one with the same, one new product.
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 * @magentoDataFixture Magento/Catalog/_files/product_simple.php
 * @magentoDataFixture Magento/Catalog/_files/second_product_simple.php
 */
class ImportedProductsTest extends TestCase
{
    private const EVENTS = ['created', 'updated', 'price_changed', 'status_changed'];

    /** @var object records [event, message] */
    private object $queue;

    protected function setUp(): void
    {
        $this->queue = new class implements AsyncEventPublisherInterface {
            public array $messages = [];

            public function publish(string $eventName, array $data, int $storeId): void
            {
                $this->messages[] = [$eventName, $data];
            }
        };
        $objectManager = Bootstrap::getObjectManager();
        $objectManager->addSharedInstance($this->queue, AsyncEventPublisherInterface::class, true);
        $objectManager->removeSharedInstance(EventPublisher::class);

        $resource = $objectManager->get(ResourceConnection::class);
        foreach (self::EVENTS as $event) {
            $resource->getConnection()->insert($resource->getTableName('async_event_subscriber'), [
                'event_name' => 'catalog.product.' . $event,
                'recipient_url' => 'workflow:0',
                'verification_token' => 'x',
                'status' => 1,
                'metadata' => 'workflow',
                'store_id' => 0,
                'subscribed_at' => '2026-01-01 00:00:00',
            ]);
        }
    }

    protected function tearDown(): void
    {
        $objectManager = Bootstrap::getObjectManager();
        $objectManager->removeSharedInstance(AsyncEventPublisherInterface::class, true);
        $objectManager->removeSharedInstance(EventPublisher::class);
    }

    /**
     * @magentoConfigFixture default/mageos_workflows/general/suppress_bulk_imports 0
     */
    public function testEveryProductFiresOnce(): void
    {
        $this->import();

        $count = array_count_values(array_column($this->queue->messages, 0));
        ksort($count);
        $this->assertSame([
            'catalog.product.created' => 1,
            'catalog.product.price_changed' => 1,
            'catalog.product.updated' => 3,
        ], $count);
        $prices = array_values(array_filter(
            $this->queue->messages,
            static fn (array $message): bool => $message[0] === 'catalog.product.price_changed'
        ));
        $data = $prices[0][1][EventPublisher::KEY_DATA];
        $this->assertSame(['simple', 10.0, 12.5], [$data['sku'], $data['from_price'], $data['to_price']]);
    }

    /**
     * @magentoConfigFixture default/mageos_workflows/general/suppress_bulk_imports 1
     */
    public function testTheSettingKeepsWorkflowsSilent(): void
    {
        $this->import();

        $this->assertSame([], $this->queue->messages);
    }

    /**
     * Adobe Commerce names existing products by row_id. Any other column does for the test.
     *
     * @magentoConfigFixture default/mageos_workflows/general/suppress_bulk_imports 0
     */
    public function testFindsProductsThatAreNotNamedByTheirId(): void
    {
        $objectManager = Bootstrap::getObjectManager();
        $products = $objectManager->create(ProductResource::class);
        (new \ReflectionProperty(AbstractEntity::class, 'linkIdField'))->setValue($products, 'sku');
        $observer = $objectManager->create(ImportedProducts::class, ['productResource' => $products]);

        $import = (new \ReflectionClass(ImportProduct::class))->newInstanceWithoutConstructor();
        $observer->beforeSaveProductEntity($import, [], [['sku' => 'simple']]);
        $observer->execute(new Observer());
        $this->sendEvents();

        $this->assertSame(['catalog.product.updated'], array_column($this->queue->messages, 0));
        $this->assertStringContainsString(
            (string) $products->getIdBySku('simple'),
            (string) json_encode($this->queue->messages[0][1])
        );
    }

    private function import(): void
    {
        $objectManager = Bootstrap::getObjectManager();
        $directory = $objectManager->get(Filesystem::class)->getDirectoryWrite(DirectoryList::VAR_IMPORT_EXPORT);
        $columns = 'sku,store_view_code,attribute_set_code,product_type,product_websites,name,price,product_online';
        $directory->writeFile('workflow-products.csv', $columns . "\n"
            . "simple,,Default,simple,base,Simple Product,12.5,1\n"
            . "simple,default,,simple,,Name in the store view,,\n"
            . "simple2,,Default,simple,base,Simple Product2,10,1\n"
            . "workflow-new,,Default,simple,base,New,5,1\n");
        $import = $objectManager->create(Import::class);
        $import->setData([
            Import::FIELD_NAME_VALIDATION_STRATEGY => 'validation-stop-on-errors',
            Import::FIELD_NAME_ALLOWED_ERROR_COUNT => 0,
            'entity' => 'catalog_product',
            'behavior' => Import::BEHAVIOR_APPEND,
        ]);
        $this->assertTrue($import->validateSource(Import\Adapter::findAdapterFor(
            $directory->getAbsolutePath('workflow-products.csv'),
            $directory
        )), implode("\n", array_map(
            static fn ($error): string => (string) $error->getErrorMessage(),
            $import->getErrorAggregator()->getAllErrors()
        )));
        $this->assertTrue($import->importSource());
        $this->sendEvents();
    }

    /**
     * The test runs in a transaction, events are sent when it is committed
     */
    private function sendEvents(): void
    {
        $connection = Bootstrap::getObjectManager()->get(ResourceConnection::class)->getConnection();
        foreach (CallbackPool::get(spl_object_hash($connection)) as $callback) {
            $callback();
        }
    }
}

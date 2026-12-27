<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Test\Integration\Model;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Sales\Model\Order;
use Magento\Sales\Model\ResourceModel\Order\Grid\Collection as OrderGrid;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Tags\Api\CustomerNoteInterface;
use MageOS\Tags\Api\OrderFieldManagementInterface;
use MageOS\Tags\Api\TagManagementInterface;
use MageOS\Tags\Model\ResourceModel\Tag;
use MageOS\Tags\Model\TagCatalog;
use MageOS\Tags\Model\TagWriter;
use PHPUnit\Framework\TestCase;

/**
 * Tags, custom fields and notes with the real tables
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class TagsTest extends TestCase
{
    /**
     * @magentoDataFixture Magento/Sales/_files/order.php
     */
    public function testTagsOfAnOrder(): void
    {
        $tags = $this->get(TagManagementInterface::class);
        $orderId = $this->getOrderId();

        $added = $tags->add('order', $orderId, ['VIP', ' Über  100 € ', 'vip', '']);
        $this->assertSame(['VIP', 'Über 100 €'], $this->sort($added));
        $added = $tags->add('order', $orderId, ['Uber 100 €']);
        $this->assertSame(['Uber 100 €', 'VIP', 'Über 100 €'], $this->sort($added));
        $this->assertSame(['VIP'], $tags->remove('order', $orderId, ['über 100 €', 'UBER 100 €', 'never there']));
        $this->assertSame(['Gift', 'VIP'], $this->sort($tags->replace('order', $orderId, ['Gift', 'vip'])));

        $grid = $this->create(OrderGrid::class)->addFieldToFilter('mageos_tags', ['in' => $this->getIds(['Gift'])]);
        $this->assertSame([$orderId], array_map('intval', $grid->getAllIds()));
        $this->assertSame('Gift, VIP', current($grid->getItems())->getData('mageos_tags'));
    }

    /**
     * @magentoDataFixture Magento/Sales/_files/order.php
     */
    public function testWhatIsNotPossibleChangesNothing(): void
    {
        $tags = $this->get(TagManagementInterface::class);
        $orderId = $this->getOrderId();
        $many = array_map(static fn (int $number): string => 'Tag ' . $number, range(1, TagWriter::MAX_TAGS));
        $tags->add('order', $orderId, $many);

        foreach ([
            [$orderId, ['One more'], LocalizedException::class],
            [$orderId, ['a, b'], LocalizedException::class],
            [$orderId, [str_repeat('x', 61)], LocalizedException::class],
            [999999, ['VIP'], NoSuchEntityException::class],
        ] as [$id, $names, $expected]) {
            try {
                $tags->add('order', $id, $names);
                $this->fail('Not refused: ' . $names[0]);
            } catch (LocalizedException $e) {
                $this->assertInstanceOf($expected, $e);
            }
        }
        $this->assertCount(TagWriter::MAX_TAGS, $tags->getList('order', $orderId));
        $this->assertSame([], $this->getIds(['One more', 'VIP']), 'No tag that nothing has');
    }

    /**
     * @magentoDataFixture Magento/Catalog/_files/product_simple.php
     * @magentoDataFixture Magento/Customer/_files/customer.php
     */
    public function testRenameMergeAndDeleteReachEveryRecord(): void
    {
        $tags = $this->get(TagManagementInterface::class);
        $catalog = $this->get(TagCatalog::class);
        $productId = (int) $this->get(ProductRepositoryInterface::class)->get('simple')->getId();
        $tags->add('product', $productId, ['Sale', 'Summer']);
        $tags->add('customer', 1, ['Sales']);
        $ids = $this->getIds(['Sale', 'Sales', 'Summer']);

        $this->assertSame('SALE', $catalog->rename($ids['Sale'], 'SALE'));
        try {
            $catalog->rename($ids['Sale'], 'sales');
            $this->fail('Two tags with the same name');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('already a tag', $e->getMessage());
        }
        $this->assertSame('Sales', $catalog->merge([$ids['Sale'], $ids['Sales']], 'sales'));
        $this->assertSame(['Sales', 'Summer'], $this->sort($tags->getList('product', $productId)));
        $this->assertSame(['Sales'], $tags->getList('customer', 1));

        $this->assertSame(1, $catalog->delete([$ids['Sales']]));
        $this->assertSame(['Summer'], $tags->getList('product', $productId));
        $this->assertSame([], $tags->getList('customer', 1));

        $this->get(ProductRepositoryInterface::class)->deleteById('simple');
        $this->expectException(NoSuchEntityException::class);
        $tags->getList('product', $productId);
    }

    /**
     * @magentoDataFixture Magento/Sales/_files/order.php
     */
    public function testCustomFieldsOfAnOrder(): void
    {
        $fields = $this->get(OrderFieldManagementInterface::class);
        $orderId = $this->getOrderId();

        $fields->set($orderId, 'Invoice number', 'A-1');
        $this->assertSame('Invoice number', $fields->set($orderId, 'invoice Number', 'A-2')->getName());
        $fields->set($orderId, 'Größe', 'XL');
        $values = [];
        foreach ($fields->getList($orderId) as $field) {
            $values[$field->getName()] = $field->getValue();
        }
        $this->assertSame(['Größe' => 'XL', 'Invoice number' => 'A-2'], $values);
        $this->assertTrue($fields->remove($orderId, 'grösse') || $fields->remove($orderId, 'Größe'));
        $this->assertFalse($fields->remove($orderId, 'Größe'));

        $this->expectException(NoSuchEntityException::class);
        $fields->set(999999, 'Invoice number', 'A-3');
    }

    /**
     * @magentoDataFixture Magento/Customer/_files/customer.php
     */
    public function testTheNoteStaysOutOfTheCustomersData(): void
    {
        $note = $this->get(CustomerNoteInterface::class);
        $this->assertSame('', $note->get(1));
        $note->save(1, " Pays late \n");
        $this->assertSame('Pays late', $note->get(1));
        $customer = $this->get(CustomerRepositoryInterface::class)->getById(1);
        $this->assertNull($customer->getCustomAttribute('staff_note'));
        $note->save(1, '');
        $this->assertSame('', $note->get(1));
    }

    private function getOrderId(): int
    {
        return (int) $this->create(Order::class)->loadByIncrementId('100000001')->getId();
    }

    /**
     * @param string[] $names
     * @return array<string, int>
     */
    private function getIds(array $names): array
    {
        $keys = array_map('mb_strtolower', $names);
        $ids = [];
        foreach ($this->get(Tag::class)->find(array_combine($keys, $names)) as $id => $name) {
            $ids[$name] = (int) $id;
        }
        return $ids;
    }

    /**
     * @param string[] $names
     * @return string[]
     */
    private function sort(array $names): array
    {
        sort($names);
        return $names;
    }

    private function get(string $class): object
    {
        return Bootstrap::getObjectManager()->get($class);
    }

    private function create(string $class): object
    {
        return Bootstrap::getObjectManager()->create($class);
    }
}

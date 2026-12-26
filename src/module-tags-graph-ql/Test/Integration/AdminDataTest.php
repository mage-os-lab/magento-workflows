<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);


namespace MageOS\TagsGraphQl\Test\Integration;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\GraphQl\Query\Fields;
use Magento\Framework\GraphQl\Query\QueryProcessor;
use Magento\Framework\GraphQl\Schema\SchemaGeneratorInterface;
use Magento\GraphQl\Model\Query\ContextFactoryInterface;
use Magento\Sales\Model\Order;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Tags\Api\CustomerNoteInterface;
use MageOS\Tags\Api\OrderFieldManagementInterface;
use MageOS\Tags\Api\TagManagementInterface;
use MageOS\TagsGraphQl\Model\Access;
use MageOS\TagsGraphQl\Test\PermissionFixture;
use PHPUnit\Framework\TestCase;

/**
 * Run the installed schema through Magento's GraphQL processor against actual shop records.
 *
 * @magentoAppArea graphql
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class AdminDataTest extends TestCase
{
    private const ORDER_ACCESS = [
        'Magento_Sales::actions_view',
        'MageOS_Tags::tags',
        'MageOS_Tags::order_tags',
        'MageOS_Tags::order_fields',
    ];

    /**
     * @magentoDataFixture Magento/Sales/_files/order.php
     */
    public function testTheMutationUsesSharedTagsAndNormalizesTheNames(): void
    {
        $id = $this->orderId();
        $result = $this->execute(<<<GQL
            mutation {
                add: updateAdminRecordTags(record_type: ORDER, record_id: $id, operation: ADD, tags: [" VIP ", "vip"])
                replace: updateAdminRecordTags(record_type: ORDER, record_id: $id, operation: REPLACE, tags: ["Packed"])
                remove: updateAdminRecordTags(record_type: ORDER, record_id: $id, operation: REMOVE, tags: ["Packed"])
            }
            GQL, self::ORDER_ACCESS);
        $this->assertSame(['add' => ['VIP'], 'replace' => ['Packed'], 'remove' => []], $this->success($result));
        $this->assertSame([], Bootstrap::getObjectManager()->get(TagManagementInterface::class)->getList('order', $id));
    }

    /**
     * @magentoDataFixture Magento/Catalog/_files/product_simple.php
     */
    public function testProductsUseTheCatalogEntityId(): void
    {
        $om = Bootstrap::getObjectManager();
        $id = (int) $om->get(ProductRepositoryInterface::class)->get('simple')->getId();
        $result = $this->execute(<<<GQL
            mutation {
                updateAdminRecordTags(record_type: PRODUCT, record_id: $id, operation: ADD, tags: ["Fragile"])
            }
            GQL, ['Magento_Catalog::products', 'MageOS_Tags::product_tags'], UserContextInterface::USER_TYPE_ADMIN);
        $this->assertSame(['Fragile'], $this->success($result)['updateAdminRecordTags']);
        $this->assertSame(['Fragile'], $om->get(TagManagementInterface::class)->getList('product', $id));
    }

    public function testAGuestCannotDistinguishMissingRecords(): void
    {
        $result = $this->execute(<<<GQL
            {
                adminRecordTags(record_type: ORDER, record_id: 0)
                adminOrderFields(order_id: 2147483647) { value }
                adminCustomerNote(customer_id: 1)
            }
            GQL, self::ORDER_ACCESS, UserContextInterface::USER_TYPE_GUEST);
        $this->assertDenied($result, 3);
    }

    /**
     * @magentoDataFixture Magento/Sales/_files/order.php
     */
    public function testReadsOrderFieldsAndTagsCreatedByAnotherClient(): void
    {
        $id = $this->orderId();
        $om = Bootstrap::getObjectManager();
        $om->get(TagManagementInterface::class)->add('order', $id, ['Review']);
        $field = $om->get(OrderFieldManagementInterface::class)->set($id, 'Bin', 'A2');
        $result = $this->execute(<<<GQL
            {
                adminRecordTags(record_type: ORDER, record_id: $id)
                adminOrderFields(order_id: $id) { name code value }
            }
            GQL, ['Magento_Sales::actions_view', 'MageOS_Tags::tags']);
        $data = $this->success($result);
        $this->assertSame(['Review'], $data['adminRecordTags']);
        $this->assertSame([['name' => 'Bin', 'code' => $field->getCode(), 'value' => 'A2']], $data['adminOrderFields']);
    }

    /**
     * @magentoDataFixture Magento/Sales/_files/order.php
     */
    public function testOrderFieldsAreEditableByName(): void
    {
        $id = $this->orderId();
        $result = $this->execute(<<<GQL
            mutation {
                set: setAdminOrderField(order_id: $id, name: "Bin", value: "B3") { name value }
                remove: removeAdminOrderField(order_id: $id, name: "Bin")
                again: removeAdminOrderField(order_id: $id, name: "Bin")
            }
            GQL, self::ORDER_ACCESS);
        $this->assertSame([
            'set' => ['name' => 'Bin', 'value' => 'B3'],
            'remove' => true,
            'again' => false,
        ], $this->success($result));
        $this->assertSame([], Bootstrap::getObjectManager()->get(OrderFieldManagementInterface::class)->getList($id));
    }

    /**
     * @magentoDataFixture Magento/Customer/_files/customer.php
     */
    public function testNotesAreWrittenThroughThePrivateNoteService(): void
    {
        $result = $this->execute(
            'mutation { saveAdminCustomerNote(customer_id: 1, note: "Call first") }',
            ['Magento_Customer::manage', 'MageOS_Tags::customer_note']
        );
        $this->assertSame('Call first', $this->success($result)['saveAdminCustomerNote']);
        $this->assertSame('Call first', Bootstrap::getObjectManager()->get(CustomerNoteInterface::class)->get(1));
    }

    /**
     * @magentoDataFixture Magento/Customer/_files/customer.php
     */
    public function testCustomerAccessIncludesOnlyTheGrantedFields(): void
    {
        $om = Bootstrap::getObjectManager();
        $om->get(CustomerNoteInterface::class)->save(1, 'Call first');
        $om->get(TagManagementInterface::class)->add('customer', 1, ['Wholesale']);
        $result = $this->execute(
            '{ adminCustomerNote(customer_id: 1) adminRecordTags(record_type: CUSTOMER, record_id: 1) }',
            ['Magento_Customer::manage', 'MageOS_Tags::customer_note', 'MageOS_Tags::tags']
        );
        $this->assertSame([
            'adminCustomerNote' => 'Call first',
            'adminRecordTags' => ['Wholesale'],
        ], $this->success($result));
    }

    /**
     * @magentoDataFixture Magento/Customer/_files/customer.php
     */
    public function testTagReadersCannotReadCustomerNotesEvenWithAnAlias(): void
    {
        Bootstrap::getObjectManager()->get(CustomerNoteInterface::class)->save(1, 'Call first');
        $result = $this->execute(
            '{ adminRecordTags: adminCustomerNote(customer_id: 1) }',
            ['Magento_Customer::manage', 'MageOS_Tags::tags']
        );
        $this->assertDenied($result);
        $this->assertStringNotContainsString('Call first', json_encode($result, JSON_THROW_ON_ERROR));
    }

    /**
     * @magentoDataFixture Magento/Sales/_files/order.php
     */
    public function testAStorefrontIdentityCannotChangeTagsOrFields(): void
    {
        $id = $this->orderId();
        $result = $this->execute(<<<GQL
            mutation {
                adminRecordTags: updateAdminRecordTags(record_type: ORDER, record_id: $id, operation: ADD, tags: ["VIP"])
                setAdminOrderField(order_id: $id, name: "Bin", value: "B3") { value }
            }
            GQL, self::ORDER_ACCESS, UserContextInterface::USER_TYPE_CUSTOMER);
        $this->assertDenied($result, 2);
        $this->assertSame([], Bootstrap::getObjectManager()->get(TagManagementInterface::class)->getList('order', $id));
        $this->assertSame([], Bootstrap::getObjectManager()->get(OrderFieldManagementInterface::class)->getList($id));
    }

    /**
     * @magentoDataFixture Magento/Sales/_files/order.php
     */
    public function testOversizedChangesAreRejectedWithoutOverwritingTags(): void
    {
        $id = $this->orderId();
        $service = Bootstrap::getObjectManager()->get(TagManagementInterface::class);
        $service->add('order', $id, ['Keep']);
        $tags = json_encode(array_fill(0, 101, 'Pending'), JSON_THROW_ON_ERROR);
        $result = $this->execute(<<<GQL
            mutation {
                updateAdminRecordTags(record_type: ORDER, record_id: $id, operation: REPLACE, tags: $tags)
            }
            GQL, self::ORDER_ACCESS);
        $this->assertSame('graphql-input', $result['errors'][0]['extensions']['category'] ?? '');
        $this->assertSame(['Keep'], $service->getList('order', $id));
    }

    /**
     * @param string[] $resources
     * @return array<string, mixed>
     */
    private function execute(
        string $query,
        array $resources,
        int $kind = UserContextInterface::USER_TYPE_INTEGRATION
    ): array {
        $om = Bootstrap::getObjectManager();
        $om->addSharedInstance(PermissionFixture::grant($kind, 1, $resources), Access::class);
        $om->get(Fields::class)->setQuery($query);

        return $om->get(QueryProcessor::class)->process(
            $om->get(SchemaGeneratorInterface::class)->generate(),
            $query,
            $om->get(ContextFactoryInterface::class)->create()
        );
    }

    /**
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function success(array $result): array
    {
        $this->assertEmpty($result['errors'] ?? [], json_encode($result['errors'] ?? [], JSON_THROW_ON_ERROR));
        return $result['data'];
    }

    /**
     * @param array<string, mixed> $result
     */
    private function assertDenied(array $result, int $count = 1): void
    {
        $this->assertCount($count, $result['errors'] ?? []);
        foreach ($result['errors'] as $error) {
            $this->assertSame('graphql-authorization', $error['extensions']['category'] ?? '');
        }
        foreach ($result['data'] ?? [] as $value) {
            $this->assertNull($value);
        }
    }

    private function orderId(): int
    {
        return (int) Bootstrap::getObjectManager()->create(Order::class)->loadByIncrementId('100000001')->getId();
    }
}

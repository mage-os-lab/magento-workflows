<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Integration\Variable;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\ObjectManagerInterface;
use Magento\Sales\Model\Order;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Model\Trigger\TriggerPayload;
use MageOS\Workflows\Model\Variable\VariableCatalog;
use MageOS\Workflows\Model\Variable\VariableResolver;
use MageOS\Workflows\Model\WorkflowExecution;
use PHPUnit\Framework\TestCase;

/**
 * Texts for people with real records: every kind of record knows what its choices are called
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 */
class ReadableTextTest extends TestCase
{
    private ObjectManagerInterface $objectManager;

    protected function setUp(): void
    {
        $this->objectManager = Bootstrap::getObjectManager();
    }

    /**
     * @magentoDataFixture Magento/Sales/_files/order.php
     */
    public function testAnOrderReadsLikeInTheAdmin(): void
    {
        $orderId = (int) $this->objectManager->create(Order::class)->loadByIncrementId('100000001')->getId();
        // Without the payment module a historical order must still show its original method code.
        $method = $this->objectManager->get(ModuleManager::class)->isEnabled('Magento_OfflinePayments')
            ? 'Check / Money order'
            : 'checkmo';

        $this->assertSame(
            '100000001 for $100.00, Processing, ' . $method . ', United States, guest: Yes',
            $this->write(
                '{{ trigger.increment_id }} for {{ trigger.grand_total }}, {{ trigger.status }}, '
                    . '{{ trigger.payment_method }}, {{ trigger.shipping_country }}, guest: {{ trigger.customer_is_guest }}',
                'sales_order',
                $orderId
            )
        );
        $this->assertSame(
            '2 × Simple Product (simple)',
            $this->write('{{ trigger.items | lines }}', 'sales_order', $orderId)
        );
        $this->assertSame(
            'Los Angeles, 11111111',
            $this->write(
                '{{ trigger.billing_address.city }}, {{ trigger.shipping_address.telephone }}',
                'sales_order',
                $orderId
            )
        );
    }

    /**
     * @magentoDataFixture Magento/Checkout/_files/quote_with_simple_product_saved.php
     */
    public function testACartHasItsProductsAndALinkEvenOnceItWasOrdered(): void
    {
        $connection = $this->objectManager->get(ResourceConnection::class)->getConnection();
        $quoteId = (int) $connection->fetchOne($connection->select()->from('quote', ['MAX(entity_id)']));
        $connection->update('quote', ['is_active' => 0], ['entity_id = ?' => $quoteId]);

        $items = $this->objectManager->get(VariableCatalog::class)
            ->getSamplePayload('event', 'quote.abandoned', 'quote', $quoteId)['items'];
        $this->assertSame(['simple'], array_column($items, 'sku'));
        $this->assertStringContainsString(
            '/open-cart/?k=' . $quoteId . '-',
            $this->write('{{ trigger.cart_url }}', 'quote', $quoteId)
        );
    }

    /**
     * @magentoDataFixture Magento/Customer/_files/customer.php
     * @magentoDataFixture Magento/Catalog/_files/product_simple.php
     */
    public function testTheCustomerOfAReviewCanBeWrittenTo(): void
    {
        $customer = $this->objectManager->get(CustomerRepositoryInterface::class)->get('customer@example.com');
        $payload = $this->objectManager->get(TriggerPayload::class)
            ->complete('catalog_product', 1, ['customer_id' => (int) $customer->getId()]);

        $this->assertSame('customer@example.com', $payload['customer_email']);
        $this->assertSame($customer->getFirstname(), $payload['customer_firstname']);
    }

    /**
     * @magentoDataFixture Magento/Customer/_files/customer.php
     */
    public function testAStepOffersTheFieldsOfTheFirstRecordItFound(): void
    {
        $action = $this->objectManager->get(ActionPool::class)->get('data.find_customers');
        $conditions = json_encode(['type' => 'search.group', 'aggregator' => 'all', 'value' => '1', 'conditions' => [
            ['type' => 'search.field', 'attribute' => 'email', 'operator' => '==', 'value' => 'customer@example.com'],
        ]]);
        $example = $action->getExample(['conditions' => $conditions]);
        $this->assertSame('customer@example.com', $example['email']);

        $ctx = $this->context([], ['find' => ['items' => [$example]]]);
        $this->assertSame(
            'customer@example.com, General',
            $this->objectManager->get(VariableResolver::class)
                ->resolveMessage('{{ steps.find.first.email }}, {{ steps.find.first.group_id }}', $ctx)
        );
    }

    private function write(string $text, string $entityType, int $entityId): string
    {
        $payload = $this->objectManager->get(TriggerPayload::class)->complete($entityType, $entityId, []);
        return $this->objectManager->get(VariableResolver::class)
            ->resolveMessage($text, $this->context($payload, [], $entityType));
    }

    private function context(array $trigger, array $steps, string $entityType = 'none'): ExecutionContext
    {
        $execution = $this->objectManager->create(WorkflowExecution::class);
        $execution->setStoreId(1);
        return new ExecutionContext($execution, $trigger, $steps, ['entity_type' => $entityType]);
    }
}

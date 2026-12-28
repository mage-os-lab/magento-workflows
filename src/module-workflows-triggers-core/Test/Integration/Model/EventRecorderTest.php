<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTriggersCore\Test\Integration\Model;

use Magento\Store\Model\StoreManagerInterface;
use MageOS\AsyncEvents\Service\AsyncEvent\EventDispatcher;
use MageOS\Workflows\Model\Trigger\TriggerAvailability;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;
use MageOS\WorkflowsTriggersCore\Model\EventRecorder;
use MageOS\WorkflowsTriggersCore\Service\EventPublisher;
use PHPUnit\Framework\TestCase;

/**
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class EventRecorderTest extends TestCase
{
    use WorkflowEngineTestTrait;

    private const EVENT = 'sales.order.status_changed';

    public function testTheFirstDeliveryGoesToTheRequesterOnlyAndCannotStartAWorkflow(): void
    {
        $record = $this->om()->get(TriggerAvailability::class)->getRecorder();
        self::assertNotNull($record);
        self::assertTrue($record->supports('sales_order', self::EVENT));
        self::assertFalse($record->supports('customer', self::EVENT));
        self::assertFalse($record->supports('sales_order', 'sales.invoice.unpaid'));
        self::assertFalse($record->supports('sales_order', 'made.up'));
        self::assertTrue($record->supports('catalog_product', 'catalog.product.updated'));
        self::assertFalse($record->supports('catalog_product', 'catalog.product.deleted'));
        $before = $this->db()->fetchCol($this->db()->select()->from(
            $this->table('mageos_workflow_execution'),
            'execution_id'
        ));
        $window = $record->start(81, 31, self::EVENT, []);
        self::assertSame(300, $window['seconds']);
        $id = $window['id'];
        self::assertSame([], $record->take(81, 31, self::EVENT, [], $id));
        self::assertTrue($this->om()->get(EventPublisher::class)->isUsed(self::EVENT));
        $dispatcher = $this->om()->get(EventDispatcher::class);
        $dispatcher->dispatch(self::EVENT, [
            'entity_id' => 72, 'from_status' => 'pending', 'to_status' => 'processing',
            'customer_email' => 'private@example.org', 'password_hash' => 'secret',
            'grand_total' => 'unsafe', 'items' => [['note' => 'private']],
        ]);
        $sample = $this->db()->fetchOne($this->db()->select()->from(
            $this->table('mageos_workflow_recording'),
            'sample'
        )->where('user_id = ?', 81));
        self::assertNotEmpty($sample);
        self::assertStringNotContainsString('processing', $sample);
        self::assertFalse($this->listens(self::EVENT));
        $dispatcher->dispatch(self::EVENT, ['entity_id' => 88]);
        self::assertNull($record->take(22, 31, self::EVENT, [], $id));
        self::assertNull($record->take(81, 32, self::EVENT, [], $id));
        self::assertNull($record->take(81, 31, 'sales.order.created', [], $id));
        self::assertNull($record->take(81, 31, self::EVENT, [1], $id));
        self::assertSame([
            'record' => 72, 'values' => ['from_status' => 'pending', 'to_status' => 'processing'],
        ], $record->take(81, 31, self::EVENT, [], $id));
        self::assertNull($record->take(81, 31, self::EVENT, [], $id));
        self::assertSame($before, $this->db()->fetchCol($this->db()->select()->from(
            $this->table('mageos_workflow_execution'),
            'execution_id'
        )));
        $log = $this->db()->fetchRow($this->db()->select()
            ->from(['l' => $this->table('async_event_subscriber_log')], ['response_data', 'serialized_data'])
            ->join(['s' => $this->table('async_event_subscriber')], 's.subscription_id = l.subscription_id', [])
            ->where('s.recipient_url = ?', 'workflow:record:' . self::EVENT)->order('l.log_id DESC')->limit(1));
        self::assertStringContainsString('preview', $log['response_data']);
        self::assertStringNotContainsString('private', $log['serialized_data']);
        self::assertStringNotContainsString('processing', $log['serialized_data']);
    }

    public function testOnlyTheMatchingWebsiteReceivesTheInvoiceAndTheParentOrder(): void
    {
        $record = $this->om()->get(EventRecorder::class);
        $event = 'sales.invoice.created';
        $store = $this->om()->get(StoreManagerInterface::class)->getDefaultStoreView();
        $websites = [(int) $store->getWebsiteId()];
        $a = $record->start(81, 31, $event, $websites)['id'];
        $b = $record->start(82, 31, $event, [999])['id'];
        $dispatcher = $this->om()->get(EventDispatcher::class);
        $dispatcher->dispatch($event, ['order_id' => 18, 'store_id' => 99999]);
        $dispatcher->dispatch($event, ['order_id' => 19]);
        $dispatcher->dispatch($event, ['order_id' => 21, 'store_id' => 0]);
        $dispatcher->dispatch($event, ['order_id' => 22, 'store_id' => 'unknown']);
        $dispatcher->dispatch($event, [
            'entity_id' => 900, 'order_id' => 20, 'grand_total' => 123.45,
            'store_id' => (int) $store->getId(), 'email' => 'private@example.org',
        ]);
        self::assertSame(['record' => 20, 'values' => ['invoice.grand_total' => '123.45']],
            $record->take(81, 31, $event, $websites, $a));
        self::assertSame([], $record->take(82, 31, $event, [999], $b));
        self::assertTrue($this->listens($event));
        $record->cancel(82, 31, $b);
        self::assertFalse($this->listens($event));
    }

    public function testAChangeForAllStoresIsRecordedForAWorkflowOfOneWebsite(): void
    {
        $record = $this->om()->get(EventRecorder::class);
        $event = 'catalog.product.updated';
        $websites = [(int) $this->om()->get(StoreManagerInterface::class)->getDefaultStoreView()->getWebsiteId()];
        $id = $record->start(81, 31, $event, $websites)['id'];
        $this->om()->get(EventDispatcher::class)->dispatch($event, ['id' => 8, 'store_id' => 99999]);
        $this->om()->get(EventDispatcher::class)->dispatch($event, ['id' => 9, 'store_id' => 'unknown']);
        $this->om()->get(EventDispatcher::class)->dispatch($event, ['id' => 7, 'sku' => 'a', 'price' => 12.5]);
        self::assertSame(
            ['record' => 7, 'values' => ['price' => '12.5']],
            $record->take(81, 31, $event, $websites, $id)
        );
    }

    public function testCustomerWebsiteIsUsedIfTheStoreIsMissing(): void
    {
        $record = $this->om()->get(EventRecorder::class);
        $event = 'customer.created';
        $store = $this->om()->get(StoreManagerInterface::class)->getDefaultStoreView();
        $websites = [(int) $store->getWebsiteId()];
        $id = $record->start(81, 31, $event, $websites)['id'];
        $dispatcher = $this->om()->get(EventDispatcher::class);
        $dispatcher->dispatch($event, ['id' => 8, 'website_id' => 999]);
        $dispatcher->dispatch($event, ['id' => 9, 'website_id' => $websites[0]]);
        self::assertSame(['record' => 9, 'values' => []], $record->take(81, 31, $event, $websites, $id));
    }

    public function testANewerWindowSurvivesALateCancelAndExpiryCleansUpWithoutAnEvent(): void
    {
        $recorder = $this->om()->get(EventRecorder::class);
        $old = $recorder->start(91, 13, self::EVENT, [])['id'];
        $event = 'sales.order.created';
        $new = $recorder->start(91, 13, $event, [])['id'];
        self::assertFalse($this->listens(self::EVENT));
        $recorder->cancel(91, 13, $old);
        $recorder->cancel(91, 11, $new);
        $recorder->cancel(92, 13, $new);
        self::assertTrue($this->listens($event));
        self::assertNull($recorder->take(91, 13, self::EVENT, [], $old));
        $table = $this->table('mageos_workflow_recording');
        $this->db()->update($table, ['expires_at' => time() - 1], ['user_id = ?' => 91]);
        self::assertNull($recorder->take(91, 13, $event, [], $new));
        $recorder->expire();
        self::assertFalse($this->listens($event));
        self::assertFalse($this->db()->fetchOne($this->db()->select()->from($table, 'user_id')->where('user_id = 91')));
    }

    private function listens(string $event): bool
    {
        return (bool) $this->db()->fetchOne($this->db()->select()
            ->from($this->table('async_event_subscriber'), 'status')->where('recipient_url = ?', 'workflow:record:' . $event));
    }
}

<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);


namespace MageOS\WorkflowsSales\Test\Integration\Engine;

use Magento\Framework\Authorization\RoleLocatorInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Sales\Api\OrderManagementInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use MageOS\Workflows\Model\DryRun\DryRunRequest;
use MageOS\Workflows\Model\DryRun\DryRunService;
use MageOS\Workflows\Model\Execution\RunAccess;
use MageOS\Workflows\Model\Lookup\RecordAccess;
use MageOS\Workflows\Model\Trigger\TriggerRegistry;
use MageOS\Workflows\Model\Trigger\TriggerSettings;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationSubject;
use MageOS\Workflows\Model\Validation\WorkflowValidator;
use MageOS\Workflows\Model\WorkflowExecution;
use MageOS\WorkflowsSales\Model\Validation\DeletedOrderCheck;
use MageOS\WorkflowsSales\Observer\OrderDeletedObserver;
use MageOS\WorkflowsTriggersCore\Service\EventPublisher;
use MageOS\WorkflowsTriggersCore\Test\Integration\RunsWorkflows;
use PHPUnit\Framework\TestCase;

/**
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class OrderDeletedTest extends TestCase
{
    use RunsWorkflows;

    protected function setUp(): void
    {
        $this->holdQueue();
    }

    /**
     * @magentoDataFixture Magento/Sales/_files/order.php
     */
    public function testTheCommittedDeletePublishesOnlyTheIdentifierAndScopeOnce(): void
    {
        $workflow = $this->listen();
        $order = $this->seededOrder();
        $id = (int) $order->getEntityId();
        $store = (int) $order->getStoreId();
        $this->om()->get(OrderManagementInterface::class)->cancel($id);
        $this->work();
        self::assertSame('canceled', $this->seededOrder()->getState());
        self::assertSame([], $this->runs($workflow));

        // The deleting extension can pass a stale model. Scope comes from the stored order.
        $order->setStoreId(0);
        $orders = $this->om()->get(OrderRepositoryInterface::class);
        $orders->delete($order);
        self::assertFalse($this->db()->fetchOne(
            $this->db()->select()->from($this->table('sales_order'), ['entity_id'])->where('entity_id = ?', $id)
        ));
        self::assertSame([], $this->queue->messages);
        $this->commit();
        $messages = array_filter($this->queue->messages, static fn (array $message): bool =>
            $message[0] === 'event.trigger' && $message[1][0] === OrderDeletedObserver::EVENT_NAME
        );
        self::assertCount(1, $messages);
        $event = reset($messages);
        $data = json_decode($event[1][1], true, 512, JSON_THROW_ON_ERROR)[EventPublisher::KEY_DATA];
        self::assertNotEmpty($data['event_id']);
        unset($data['event_id']);
        self::assertSame(['entity_id' => $id, 'store_id' => $store], $data);

        $this->queue->messages[] = $event;
        $this->work();
        $run = $this->onlyRun($workflow);
        self::assertSame('complete', $run['status'], $run['error']);
        self::assertSame('Deleted ' . $id, $run['output']['message']);
        self::assertArrayNotHasKey('customer_email', $run['trigger']);
        self::assertArrayNotHasKey('increment_id', $run['trigger']);

        $orders->delete($order);
        $this->work();
        self::assertCount(1, $this->runs($workflow));
    }

    /**
     * @magentoDataFixture Magento/Sales/_files/order.php
     */
    public function testNoListenerNeedsNoOrderSnapshot(): void
    {
        $order = $this->seededOrder();
        $this->commit();
        $profiler = $this->db()->getProfiler();
        $enabled = $profiler->getEnabled();
        try {
            $profiler->clear()->setEnabled(true);
            $this->om()->get(OrderRepositoryInterface::class)->delete($order);
            $queries = $profiler->getQueryProfiles(\Zend_Db_Profiler::SELECT) ?: [];
            foreach ($queries as $query) {
                self::assertDoesNotMatchRegularExpression('/sales_order.?.*FOR UPDATE/i', $query->getQuery());
            }
        } finally {
            $profiler->clear()->setEnabled($enabled);
        }
        $this->commit();
        self::assertSame([], $this->queue->messages);
    }

    /**
     * Exercise an outer rollback. Create the listener and data inside that same transaction.
     *
     * @magentoDbIsolation disabled
     */
    public function testAnAbortedTransactionLeavesNothingToDeliver(): void
    {
        $db = $this->db();
        $db->beginTransaction();
        try {
            $this->listen();
            $db->insert($this->table('sales_order'), ['increment_id' => 'WF-DELETE-ROLLBACK', 'store_id' => 1]);
            $id = (int) $db->lastInsertId();
            $orders = $this->om()->get(OrderRepositoryInterface::class);
            $orders->delete($orders->get($id));
            self::assertSame([], $this->queue->messages);
        } finally {
            $db->rollBack();
        }
        $this->commit();
        self::assertSame([], $this->queue->messages);
    }

    public function testARestrictedRoleCannotUseTheStartOrReadItsRun(): void
    {
        $roles = $this->createStub(RoleLocatorInterface::class);
        $roles->method('getAclRoleId')->willReturn('7');
        $authorization = $this->createStub(AuthorizationInterface::class);
        $authorization->method('isAllowed')->willReturnCallback(
            static fn (string $resource): bool => $resource !== 'Magento_Sales::actions_view'
        );
        $access = $this->om()->create(RecordAccess::class, ['roleLocator' => $roles, 'authorization' => $authorization]);
        $definition = '{"schema":5,"entry":"done","steps":{"done":{"type":"stop"}}}';
        $subject = new ValidationSubject($definition, null, 'event', OrderDeletedObserver::EVENT_NAME, 'deleted_order');
        $check = new DeletedOrderCheck($access);
        $errors = $check->check($subject, new ValidationContext(ValidationContext::MODE_ADMIN_CONTEXT));
        self::assertCount(1, $errors);
        self::assertSame('DELETED_ORDER_ACCESS', $errors[0]->getCode());
        $run = $this->om()->create(WorkflowExecution::class);
        $run->setContext('{"workflow":{"entity_type":"deleted_order"}}');
        $run->setDefinitionSnapshot($definition);
        self::assertFalse($this->om()->create(RunAccess::class, ['recordAccess' => $access])->isAllowed($run));
    }

    public function testPreviewAndTheEditorUseTheSameSampleWithoutLookingUpAnOrder(): void
    {
        $event = OrderDeletedObserver::EVENT_NAME;
        $form = $this->om()->get(TriggerSettings::class)->getForm($event);
        self::assertStringContainsString('123', $form['exampleOnly']);
        $definition = json_encode(['schema' => 5, 'entry' => 'note', 'steps' => [
            'note' => ['type' => 'action', 'action' => 'flow.log', 'next' => null, 'config' => [
                'message' => 'Deleted {{ trigger.entity_id }}',
            ]],
        ]], JSON_THROW_ON_ERROR);
        $trace = $this->om()->get(DryRunService::class)->run(new DryRunRequest(
            $definition,
            null,
            'deleted_order',
            triggerType: 'event',
            triggerRef: $event
        ));
        self::assertFalse($trace->hasErrors());
        self::assertCount(1, $trace->getSteps());
        self::assertStringContainsString('Deleted 123', $trace->getSteps()[0]->getWould());
        self::assertSame([], $this->queue->messages);
    }

    public function testOnlyTheIdIsOfferedAndOrderActionsCannotUseItAsALiveOrder(): void
    {
        $registry = $this->om()->get(TriggerRegistry::class);
        $start = $registry->getByEvent(OrderDeletedObserver::EVENT_NAME);
        self::assertSame('deleted_order', $start['entity']);
        self::assertSame(['entity_id'], array_column($registry->getEntity($start['entity'])['fields'], 'name'));
        $definition = json_encode(['schema' => 5, 'entry' => 'a', 'steps' => [
            'a' => ['type' => 'action', 'action' => 'order.hold', 'config' => [], 'next' => null],
        ]], JSON_THROW_ON_ERROR);
        foreach (['deleted_order' => 'RECORD_TYPE_ACTION_MISMATCH', 'none' => 'DELETED_ORDER_TYPE'] as $type => $code) {
            $result = $this->om()->get(WorkflowValidator::class)->validate(
                new ValidationSubject($definition, null, 'event', OrderDeletedObserver::EVENT_NAME, $type, null, true),
                new ValidationContext(ValidationContext::MODE_SYSTEM)
            );
            self::assertTrue($result->hasErrorWithCode($code));
        }
    }

    private function listen(): int
    {
        return $this->workflow(OrderDeletedObserver::EVENT_NAME, 'deleted_order', [
            ['flow.log', ['message' => 'Deleted {{ trigger.entity_id }}']],
        ]);
    }
}

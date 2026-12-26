<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTags\Test\Integration;

use Magento\Customer\Model\Customer;
use MageOS\Tags\Api\OrderFieldManagementInterface;
use MageOS\Tags\Api\TagManagementInterface;
use MageOS\Tags\Model\TagWriter;
use MageOS\WorkflowsTriggersCore\Test\Integration\RunsWorkflows;
use PHPUnit\Framework\TestCase;

/**
 * Tags start workflows, and workflows change tags and custom fields
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 * @magentoDataFixture Magento/Sales/_files/order_with_customer.php
 */
class TagStepsTest extends TestCase
{
    use RunsWorkflows;

    private TagManagementInterface $tags;

    protected function setUp(): void
    {
        $this->holdQueue();
        $this->tags = $this->om()->get(TagManagementInterface::class);
    }

    public function testEachNewTagStartsAWorkflowAndTheStepTagsTheCustomer(): void
    {
        $added = $this->workflow('sales.order.tag_added', 'sales_order', [
            ['customer.add_tags', ['tags' => 'Order {{ trigger.tag }}']],
        ]);
        $removed = $this->workflow('sales.order.tag_removed', 'sales_order', [
            ['order.set_custom_field', [
                'name' => 'Last tag',
                'value' => '{{ trigger.tag }}, left: {{ trigger.tags }}',
            ]],
        ]);
        $orderId = (int) $this->seededOrder()->getId();

        $this->tags->add('order', $orderId, ['Gift', 'VIP']);
        $this->tags->add('order', $orderId, ['vip']);
        $this->work();
        self::assertSame(['complete', 'complete'], array_column($this->runs($added), 'status'));
        self::assertSame(['Order Gift', 'Order VIP'], $this->tags->getList('customer', 1));
        self::assertSame([], $this->runs($removed));

        $this->tags->remove('order', $orderId, ['Gift']);
        $this->work();
        $run = $this->onlyRun($removed);
        self::assertSame([$orderId, 'complete'], [$run['entity'], $run['status']], $run['error']);
        $field = $this->om()->get(OrderFieldManagementInterface::class)->getList($orderId)[0];
        self::assertSame(['Last tag', 'Gift, left: VIP'], [$field->getName(), $field->getValue()]);
    }

    /**
     * Two tags in one step are two events, and the workflow may be about the second
     */
    public function testAWorkflowForOneTagHearsOfItInALongerList(): void
    {
        $this->workflow('customer.tag_added', 'customer', [['customer.add_tags', ['tags' => 'One,Two,Three']]]);
        $two = $this->workflow(
            'customer.tag_added',
            'customer',
            [['customer.remove_tags', ['tags' => 'One, three']]],
            $this->triggerCondition('tag', 'Two')
        );
        $this->tags->add('customer', 1, ['Start']);
        $this->work();

        $complete = array_filter($this->runs($two), static fn (array $run): bool => $run['status'] === 'complete');
        self::assertCount(1, $complete, (string) json_encode($this->runs($two)));
        self::assertSame(['Start', 'Two'], $this->tags->getList('customer', 1));
    }

    /**
     * Also when a workflow adds several tags, and also for related records
     */
    public function testAWorkflowRunsOnceForEachTagOfAStep(): void
    {
        $orderId = (int) $this->seededOrder()->getId();
        $this->workflow('customer.tag_added', 'customer', [
            ['customer.add_tags', ['tags' => 'One,Two']],
            ['customer.add_tags', ['tags' => 'Two,Three']],
        ], $this->triggerCondition('tag', 'Start'));
        $each = $this->workflow('customer.tag_added', 'customer', [
            ['customer.set_note', ['note' => '{{ trigger.tag }}']],
        ]);
        $orders = (int) $this->createWorkflow([
            'triggerRef' => 'customer.tag_added',
            'entityType' => 'sales_order',
            'fanOut' => ['relation' => 'customer.open_orders'],
            'definition' => ['schema' => 5, 'entry' => 's1', 'steps' => [
                's1' => ['type' => 'action', 'action' => 'order.add_comment', 'config' => ['comment' => 'Tagged']],
            ]],
        ])->getWorkflowId();
        $this->tags->add('customer', 1, ['Start']);
        $this->work();

        foreach ([$each, $orders] as $id) {
            self::assertSame(array_fill(0, 4, 'complete'), array_column($this->runs($id), 'status'));
        }
        self::assertSame([$orderId], array_values(array_unique(array_column($this->runs($orders), 'entity'))));
    }

    public function testStepsThatCantDoTheirJobSaySo(): void
    {
        $tooMany = implode(',', range(1, TagWriter::MAX_TAGS + 1));
        $steps = [
            'full' => [['order.add_tags', ['tags' => $tooMany]], ['order.add_comment', ['comment' => 'Tagged']]],
            'guest' => [['customer.add_tags', ['tags' => 'VIP']]],
            'none' => [['order.remove_tags', ['tags' => 'VIP']]],
        ];
        $ids = [];
        foreach ($steps as $name => $list) {
            $ids[$name] = $this->workflow('sales.order.comment_added', 'sales_order', $list);
        }
        $order = $this->seededOrder();
        $order->setCustomerId(null)->setCustomerIsGuest(1)->addCommentToStatusHistory('Go');
        $order->save();
        $this->work();

        $full = $this->onlyRun($ids['full']);
        self::assertSame(['failed', ['failed']], [$full['status'], $full['steps']]);
        self::assertStringContainsString('too many tags', $full['error']);
        self::assertSame([], $this->tags->getList('order', (int) $order->getId()));
        foreach (['guest', 'none'] as $name) {
            $run = $this->onlyRun($ids[$name]);
            self::assertSame(['complete', ['skipped']], [$run['status'], $run['steps']], $name);
        }
    }

    public function testTheTagOfADeletedCustomerIsNoSurprise(): void
    {
        $id = $this->workflow('customer.tag_added', 'customer', [['customer.add_tags', ['tags' => 'Welcome']]]);
        $this->tags->add('customer', 1, ['New']);
        $this->om()->get(\Magento\Framework\Registry::class)->register('isSecureArea', true);
        $this->om()->create(Customer::class)->load(1)->delete();
        $this->work();

        $run = $this->onlyRun($id);
        self::assertSame(['skipped', ['skipped']], [$run['status'], $run['steps']]);
        self::assertStringContainsString('was deleted', $run['error']);
    }

    private function triggerCondition(string $field, string $value): string
    {
        return (string) json_encode([
            'type' => \MageOS\WorkflowsCustomer\Model\Rule\Condition\Customer\Combine::class,
            'aggregator' => 'all',
            'value' => '1',
            'conditions' => [[
                'type' => \MageOS\Workflows\Model\Rule\Condition\TriggerData::class,
                'attribute' => $field,
                'operator' => '==',
                'value' => $value,
            ]],
        ]);
    }
}

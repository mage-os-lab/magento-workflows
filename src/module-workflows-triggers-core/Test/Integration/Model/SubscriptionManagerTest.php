<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTriggersCore\Test\Integration\Model;

use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;
use PHPUnit\Framework\TestCase;

/**
 * @magentoDbIsolation enabled
 */
class SubscriptionManagerTest extends TestCase
{
    use WorkflowEngineTestTrait;

    public function testAWorkflowWithAnotherTriggerListensToThatOne(): void
    {
        $workflow = $this->createWorkflow([
            'status' => WorkflowInterface::STATUS_ENABLED,
            'triggerRef' => 'sales.order.created',
            'definition' => ['schema' => 1, 'entry' => 's', 'steps' => ['s' => ['type' => 'stop']]],
        ]);
        self::assertSame(['sales.order.created'], $this->getEvents($workflow));

        $workflow->setTriggerRef('sales.order.shipped');
        $this->om()->get(WorkflowRepositoryInterface::class)->save($workflow);

        self::assertSame(['sales.order.shipped'], $this->getEvents($workflow));
    }

    /**
     * @return string[]
     */
    private function getEvents(WorkflowInterface $workflow): array
    {
        return $this->db()->fetchCol(
            $this->db()->select()->from($this->table('async_event_subscriber'), 'event_name')
                ->where('recipient_url = ?', 'workflow:' . $workflow->getWorkflowId())
                ->where('status = 1')
        );
    }
}

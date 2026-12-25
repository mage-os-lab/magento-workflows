<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Test\Integration\Model\Coupon;

use Magento\Framework\App\ResourceConnection;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\WorkflowsSales\Model\Coupon\CouponRecipients;
use PHPUnit\Framework\TestCase;

/**
 * @magentoDbIsolation enabled
 */
class CouponRecipientsTest extends TestCase
{
    public function testAPersonGetsOneCodePerWorkflow(): void
    {
        $recipients = Bootstrap::getObjectManager()->get(CouponRecipients::class);
        $workflow = $this->createWorkflow();

        $this->assertTrue($recipients->claim($workflow, 'run-1:code:0', 'jane@example.com'));
        $this->assertTrue($recipients->claim($workflow, 'run-1:code:0', 'jane@example.com'), 'It may try again');
        $this->assertFalse($recipients->claim($workflow, 'run-1:code:1', 'jane@example.com'));
        $this->assertFalse($recipients->claim($workflow, 'run-2:code:0', ' Jane@Example.com'));
        $this->assertTrue($recipients->has($workflow, 'run-2:code:0', 'jane@example.com'));
        $this->assertTrue($recipients->claim($workflow, 'run-2:code:0', 'joe@example.com'));
        $this->assertTrue($recipients->claim($this->createWorkflow(), 'run-3:code:0', 'jane@example.com'));

        $recipients->release($workflow, 'run-2:code:0', 'jane@example.com');
        $this->assertFalse($recipients->claim($workflow, 'run-2:code:0', 'jane@example.com'), 'The first has it');
        $recipients->release($workflow, 'run-1:code:0', 'jane@example.com');
        $this->assertTrue($recipients->claim($workflow, 'run-2:code:0', 'jane@example.com'));

        $resource = Bootstrap::getObjectManager()->get(ResourceConnection::class);
        $stored = $resource->getConnection()->fetchAll(
            $resource->getConnection()->select()->from($resource->getTableName('mageos_workflow_coupon_recipient'))
        );
        $this->assertStringNotContainsString('jane', strtolower((string) json_encode($stored)));
    }

    private function createWorkflow(): int
    {
        $workflow = Bootstrap::getObjectManager()->create(WorkflowInterface::class);
        $workflow->setName('Test')->setTriggerType('manual')->setTriggerRef('manual')->setEntityType('customer')
            ->setStatus(WorkflowInterface::STATUS_DISABLED)
            ->setDefinition((string) json_encode(['schema' => 5, 'entry' => 'log', 'steps' => [
                'log' => ['type' => 'action', 'action' => 'flow.log', 'config' => ['message' => 'Hi'], 'next' => null],
            ]]));

        return (int) Bootstrap::getObjectManager()->get(WorkflowRepositoryInterface::class)->save($workflow)
            ->getWorkflowId();
    }
}

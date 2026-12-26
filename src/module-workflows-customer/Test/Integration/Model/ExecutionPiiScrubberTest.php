<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Test\Integration\Model;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\Registry;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;
use MageOS\WorkflowsCustomer\Model\ExecutionPiiScrubber;
use PHPUnit\Framework\TestCase;

/**
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 */
class ExecutionPiiScrubberTest extends TestCase
{
    use WorkflowEngineTestTrait;

    /**
     * @magentoDataFixture Magento/Customer/_files/customer.php
     */
    public function testTheNightAfterACustomerWasDeletedNoRunKnowsThem(): void
    {
        $customers = $this->om()->get(CustomerRepositoryInterface::class);
        $customer = $customers->get('customer@example.com');
        $ownRun = $this->addRun('customer', (int) $customer->getId(), ['email' => 'customer@example.com', 'firstname' => 'John']);
        $orderRun = $this->addRun('sales_order', 1, ['customer_email' => 'Customer@example.com', 'customer_firstname' => 'John', 'grand_total' => 5]);
        $otherRun = $this->addRun('sales_order', 2, ['customer_email' => 'other-customer@example.org', 'customer_firstname' => 'Jane']);
        $this->db()->insert($this->table('mageos_workflow_execution_event'), [
            'execution_id' => $orderRun, 'type' => 'failed', 'message' => 'No mail to customer@example.com',
        ]);

        foreach ([
            [$ownRun, 'team@example.com', 'New customer: John'],
            [$orderRun, 'Customer@example.com', 'Your order'],
            [$orderRun, 'team@example.com', 'Order of John'],
            [$otherRun, 'team@example.com', 'Order of Jane'],
        ] as [$run, $recipient, $subject]) {
            $this->db()->insert($this->table('mageos_workflow_email'), [
                'execution_id' => $run, 'recipient' => $recipient, 'subject' => $subject,
            ]);
        }

        $registry = $this->om()->get(Registry::class);
        $registry->unregister('isSecureArea');
        $registry->register('isSecureArea', true);
        $customers->delete($customer);

        self::assertStringNotContainsString('John', $this->getContext($ownRun));
        self::assertStringContainsString('John', $this->getContext($orderRun), 'Left to the cron job');

        $this->om()->get(ExecutionPiiScrubber::class)->scrubEmails();

        self::assertStringNotContainsString('John', $this->getContext($orderRun));
        self::assertStringNotContainsStringIgnoringCase('customer@example.com', $this->getContext($orderRun));
        self::assertStringContainsString('"grand_total":5', $this->getContext($orderRun));
        self::assertStringContainsString('Jane', $this->getContext($otherRun));
        self::assertSame('No mail to [gdpr-redacted]', $this->db()->fetchOne(
            $this->db()->select()->from($this->table('mageos_workflow_execution_event'), 'message')
                ->where('execution_id = ?', $orderRun)
        ));
        self::assertNull($this->db()->fetchOne(
            $this->db()->select()->from($this->table('mageos_workflow_execution_step'), 'input')
                ->where('execution_id = ?', $orderRun)
        ));
        self::assertSame(
            ['[gdpr-redacted]', '[gdpr-redacted]', 'Order of Jane'],
            $this->db()->fetchCol(
                $this->db()->select()->from($this->table('mageos_workflow_email'), 'subject')->order('email_id')
            ),
            'The email to the customer is gone, those to the team no longer name them'
        );
        self::assertSame([], $this->db()->fetchCol($this->db()->select()->from($this->table('mageos_workflow_erasure'))));
    }

    /**
     * @param array<string, mixed> $trigger
     */
    private function addRun(string $entityType, int $entityId, array $trigger): int
    {
        $this->db()->insert($this->table('mageos_workflow_execution'), [
            'uuid' => uniqid('', true), 'workflow_id' => 1, 'workflow_version' => 1, 'definition_snapshot' => '{}',
            'entity_type' => $entityType, 'entity_id' => $entityId, 'store_id' => 1, 'status' => 'complete',
            'context' => json_encode(['trigger' => $trigger, 'steps' => new \stdClass()]),
            'triggered_at' => gmdate('Y-m-d H:i:s', time() - 60),
        ]);
        $executionId = (int) $this->db()->lastInsertId();
        $this->db()->insert($this->table('mageos_workflow_execution_step'), [
            'execution_id' => $executionId, 'step_key' => 's', 'status' => 'complete', 'input' => '{"text":"Dear John"}',
        ]);
        return $executionId;
    }

    private function getContext(int $executionId): string
    {
        return (string) $this->db()->fetchOne(
            $this->db()->select()->from($this->table('mageos_workflow_execution'), 'context')
                ->where('execution_id = ?', $executionId)
        );
    }
}

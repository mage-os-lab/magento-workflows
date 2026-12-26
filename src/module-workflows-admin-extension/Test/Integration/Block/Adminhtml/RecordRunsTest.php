<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminExtension\Test\Integration\Block\Adminhtml;

use Magento\Backend\Model\Auth;
use Magento\Framework\Acl\Builder;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\View\LayoutInterface;
use Magento\TestFramework\Bootstrap as TestBootstrap;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Model\Lifecycle\WorkflowLifecycle;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;
use MageOS\WorkflowsAdminExtension\Block\Adminhtml\RecordEmails;
use MageOS\WorkflowsAdminExtension\Block\Adminhtml\RecordRuns;
use MageOS\WorkflowsAdminExtension\Block\Adminhtml\RecordTab;
use PHPUnit\Framework\TestCase;

/**
 * "Workflow runs" on the page of an order says what ran, why something didn't, and what was off
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 */
class RecordRunsTest extends TestCase
{
    use WorkflowEngineTestTrait;

    private const ORDER = 4242;

    public function testSaysWhyAWorkflowDidNothing(): void
    {
        $this->seedRun('Hold <large> orders', [
            'status' => 'skipped',
            'condition_checks' => json_encode([[
                'label' => 'Shipping Country', 'operator' => 'is', 'expected' => 'Germany', 'actual' => 'Austria',
                'matched' => false,
            ]]),
        ]);
        $this->seedRun('Ask first', ['status' => 'waiting', 'waiting_for' => 'approval']);

        $html = $this->render();

        self::assertStringContainsString('Hold &lt;large&gt; orders', $html);
        self::assertStringContainsString('Didn&#039;t match: Shipping Country is Germany (it was Austria)', $html);
        self::assertStringContainsString('Needs a decision', $html);
    }

    public function testNamesTheWorkflowsThatNeverRanHere(): void
    {
        $workflow = $this->workflow('Turned off');
        Bootstrap::getObjectManager()->get(WorkflowLifecycle::class)->disable((int) $workflow->getWorkflowId());
        $this->workflow('Still new');
        $this->seedRun('Did run', ['status' => 'complete']);

        $html = $this->render();

        self::assertMatchesRegularExpression('/Turned off: off since .+ Starts with &quot;Order Created&quot;/', $html);
        self::assertMatchesRegularExpression('/Still new: on since .+/', $html);
        self::assertStringNotContainsString('Did run: ', $html);
    }

    /**
     * @magentoDataFixture Magento/Customer/_files/customer.php
     */
    public function testACustomerHasTheRunsOfTheirOrdersAndThoseThatWroteToThem(): void
    {
        $this->db()->insert($this->table('sales_order'), ['entity_id' => self::ORDER, 'customer_id' => 1]);
        $this->seedRun('Thank you', ['status' => 'complete']);
        $this->seedRun('Of a stranger', ['status' => 'complete', 'entity_id' => 4343]);
        $executionId = $this->seedRun('Price alarm', ['status' => 'complete', 'entity_id' => 4444]);
        $this->seedEmail($executionId, 'customer@example.com', 'Cheaper <now>', false);
        $this->seedEmail($executionId, 'boss@example.com', 'For the team', false);

        $html = $this->render(RecordRuns::class, 'customer', 1);
        self::assertStringContainsString('Thank you</a>', $html);
        self::assertStringContainsString('Price alarm</a>', $html);
        self::assertStringNotContainsString('Of a stranger', $html);

        $html = $this->render(RecordEmails::class, 'customer', 1);
        self::assertStringContainsString('Cheaper &lt;now&gt;', $html);
        self::assertStringContainsString('Price alarm</a>', $html);
        self::assertStringNotContainsString('For the team', $html);
    }

    public function testTheOrderListsAllEmailsOfItsRuns(): void
    {
        $executionId = $this->seedRun('Canceled', ['status' => 'complete']);
        $this->seedEmail($executionId, 'anna@example.com', 'Your order was canceled', true);
        $this->seedEmail($executionId, 'boss@example.com', 'For the team', false);

        $html = $this->render(RecordEmails::class);
        self::assertStringContainsString('anna@example.com (customer)', $html);
        self::assertStringContainsString('Your order was canceled', $html);
        self::assertStringContainsString('For the team', $html);

        Bootstrap::getObjectManager()->get(Builder::class)->getAcl()
            ->deny(TestBootstrap::ADMIN_ROLE_ID, 'Magento_Sales::actions_view');
        $html = $this->render(RecordEmails::class);
        self::assertStringNotContainsString('Your order was canceled', $html);
        self::assertStringNotContainsString('anna@example.com', $html);
    }

    /**
     * @param class-string<RecordTab> $block
     */
    private function render(
        string $block = RecordRuns::class,
        string $entityType = 'sales_order',
        int $entityId = self::ORDER
    ): string {
        $objectManager = Bootstrap::getObjectManager();
        $objectManager->get(RequestInterface::class)->setParam('order_id', $entityId);
        $auth = $objectManager->get(Auth::class);
        if (!$auth->isLoggedIn()) {
            $auth->login(TestBootstrap::ADMIN_NAME, TestBootstrap::ADMIN_PASSWORD);
        }

        return $objectManager->get(LayoutInterface::class)->createBlock($block, '', ['data' => [
            'entity_type' => $entityType,
            'id_param' => 'order_id',
        ]])->toHtml();
    }

    private function seedEmail(int $executionId, string $recipient, string $subject, bool $isToCustomer): void
    {
        $this->db()->insert($this->table('mageos_workflow_email'), [
            'execution_id' => $executionId,
            'step_key' => 's',
            'recipient' => $recipient,
            'subject' => $subject,
            'is_to_customer' => (int) $isToCustomer,
        ]);
    }

    private function workflow(string $name): WorkflowInterface
    {
        return $this->createWorkflow(['name' => $name, 'definition' => [
            'schema' => 1, 'entry' => 's', 'steps' => ['s' => ['type' => 'stop']],
        ]]);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function seedRun(string $name, array $values): int
    {
        $workflow = $this->workflow($name);
        $executionId = $this->seedExecution(
            (int) $workflow->getWorkflowId(),
            $workflow->getDefinition(),
            self::ORDER,
            1
        )->getExecutionId();
        $this->db()->update(
            $this->table('mageos_workflow_execution'),
            $values + ['entity_type' => 'sales_order'],
            ['execution_id = ?' => $executionId]
        );

        return (int) $executionId;
    }
}

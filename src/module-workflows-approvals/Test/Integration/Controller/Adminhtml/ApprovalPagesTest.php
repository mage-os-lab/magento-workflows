<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Test\Integration\Controller\Adminhtml;

use Magento\Framework\Acl\Builder;
use Magento\Framework\View\LayoutInterface;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\TestFramework\Bootstrap;
use Magento\TestFramework\TestCase\AbstractBackendController;
use MageOS\Workflows\Model\Queue\ExecuteConsumer;
use MageOS\WorkflowsApprovals\Block\Adminhtml\Approval\OpenDecisions;
use MageOS\WorkflowsApprovals\Block\Adminhtml\MenuBadge;
use MageOS\WorkflowsApprovals\Test\Integration\_files\ApprovalTestTrait;

/**
 * The question with its buttons, on its own page and on the page of the run, and the list
 *
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class ApprovalPagesTest extends AbstractBackendController
{
    use ApprovalTestTrait;

    /**
     * @var string
     */
    protected $uri = 'backend/mageos_workflows_approvals/approval/index';

    /**
     * @var string
     */
    protected $resource = 'MageOS_WorkflowsApprovals::approvals_view';

    public function testTheListStartsWithOpenOnes(): void
    {
        $this->dispatch($this->uri);
        $body = (string) $this->getResponse()->getBody();

        self::assertStringContainsString('"applied":{"status":"open","placeholder":true}', $body);
    }

    public function testClearedFiltersStayCleared(): void
    {
        $this->getRequest()->setQueryValue(['filters' => '']);
        $this->dispatch($this->uri);

        self::assertStringNotContainsString(
            '"current":{"filters":{"applied":{"status"',
            (string) $this->getResponse()->getBody()
        );
    }

    public function testTheQuestionIsOnThePageOfTheApproval(): void
    {
        $body = $this->load('approval/view', ['uuid' => $this->taskUuid($this->park())]);

        self::assertStringContainsString('<h2>Approve &lt;i&gt;the order</h2>', $body);
        self::assertStringContainsString('name="decision" value="approved"', $body);
        self::assertStringNotContainsString('name="execution_id"', $body);
    }

    public function testTheQuestionIsOnThePageOfTheRunAndLeadsBackThere(): void
    {
        $executionId = $this->park();
        $body = $this->load('execution/view', ['execution_id' => $executionId], 'mageos_workflows');

        self::assertStringContainsString('<h2>Approve &lt;i&gt;the order</h2>', $body);
        self::assertStringContainsString('name="decision" value="approved"', $body);
        self::assertStringContainsString('name="execution_id" value="' . $executionId . '"', $body);
    }

    public function testThePageOfTheRunKeepsTheQuestionForThoseWhoMaySeeApprovals(): void
    {
        $executionId = $this->park();
        $this->deny('MageOS_WorkflowsApprovals::approvals_view');
        $body = $this->load('execution/view', ['execution_id' => $executionId], 'mageos_workflows');

        self::assertStringContainsString('Waits for a decision', $body);
        self::assertStringNotContainsString('the order</h2>', $body);
    }

    public function testWhoMayNotDecideCanStillLook(): void
    {
        $uuid = $this->taskUuid($this->park());
        $this->deny('MageOS_WorkflowsApprovals::approvals_decide');

        self::assertStringContainsString(
            'You don&#039;t have the permission to decide.',
            $this->load('approval/view', ['uuid' => $uuid])
        );
    }

    public function testTheListOffersNoDecisionWithoutThePermission(): void
    {
        $this->deny('MageOS_WorkflowsApprovals::approvals_decide');

        self::assertStringNotContainsString('massApprove', $this->load('approval/index', []));
    }

    public function testShowsTheRowsWithTheirDecisions(): void
    {
        $this->park();
        $this->getRequest()->setQueryValue([
            'namespace' => 'mageos_workflow_approvals_listing',
            'filters' => ['placeholder' => 'true', 'status' => 'open'],
            'search' => 'approve <i>',
            'paging' => ['pageSize' => 20, 'current' => 1],
        ]);
        $this->getRequest()->getHeaders()->addHeaderLine('X-Requested-With', 'XMLHttpRequest');
        $this->getRequest()->getHeaders()->addHeaderLine('Accept', 'application/json');
        $this->dispatch('backend/mui/index/render');
        $data = json_decode((string) $this->getResponse()->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(1, (int) $data['totalRecords']);
        self::assertSame(['view', 'approve', 'reject'], array_keys($data['items'][0]['actions']));
        self::assertSame('in 8 hours', $data['items'][0]['due_at']);
        self::assertSame('Everyone with the permission', $data['items'][0]['assignee_role']);
    }

    public function testTheOrderSaysThatItWaitsForADecision(): void
    {
        $uuid = $this->taskUuid($this->park());

        self::assertStringContainsString('approval/view/uuid/' . $uuid, $this->renderNotice(4242));
        self::assertStringContainsString('Approve &lt;i&gt;the order', $this->renderNotice(4242));
        self::assertSame('', $this->renderNotice(4243));

        $this->deny('MageOS_WorkflowsApprovals::approvals_view');
        self::assertStringNotContainsString('approval/view', $this->renderNotice(4242));
        self::assertStringContainsString('Waits for a decision', $this->renderNotice(4242));
    }

    public function testThePageShowsTheStatusOfTheOrderNow(): void
    {
        $uuid = $this->taskUuid($this->park());
        $this->_objectManager->get(OrderRepositoryInterface::class)->get(4242)->setStatus('holded');

        $page = $this->load('approval/view', ['uuid' => $uuid]);
        self::assertMatchesRegularExpression('~<dt>Status of the order now</dt>\s*<dd>On Hold</dd>~', $page);
        $run = explode('Details for support', explode('id="mageos-run"', $page)[1])[0];
        self::assertDoesNotMatchRegularExpression('~\d:\d\d:\d\d~', $run, 'Nobody needs the seconds');
    }

    public function testTheMenuCountsWhatThePersonCanDecide(): void
    {
        $executionId = $this->park();
        self::assertStringContainsString('"count":1,"title":"1 question waits for your decision"', $this->renderBadge());

        $this->db()->update(
            $this->table('mageos_workflow_approval'),
            ['assignee_user' => 'somebody.else'],
            ['execution_id = ?' => $executionId]
        );
        self::assertSame('', $this->renderBadge());
    }

    public function testTheMenuCountsNothingForThoseWhoMayNotDecide(): void
    {
        $this->park();
        $this->deny('MageOS_WorkflowsApprovals::approvals_decide');

        self::assertSame('', $this->renderBadge());
    }

    private function renderBadge(): string
    {
        return $this->_objectManager->create(MenuBadge::class)
            ->setTemplate('MageOS_WorkflowsApprovals::menu_badge.phtml')->toHtml();
    }

    private function renderNotice(int $orderId): string
    {
        $this->getRequest()->setParams(['order_id' => $orderId]);

        return $this->_objectManager->get(LayoutInterface::class)->createBlock(OpenDecisions::class, '', [
            'data' => ['entity_type' => 'sales_order', 'id_param' => 'order_id'],
        ])->setTemplate('MageOS_WorkflowsApprovals::approval/open_decisions.phtml')->toHtml();
    }

    /**
     * @param array<string, int|string> $params
     */
    private function load(string $path, array $params, string $route = 'mageos_workflows_approvals'): string
    {
        $this->getRequest()->setParams($params);
        $this->dispatch('backend/' . $route . '/' . $path);

        return (string) $this->getResponse()->getBody();
    }

    private function deny(string $permission): void
    {
        $this->_objectManager->get(Builder::class)->getAcl()->deny(Bootstrap::ADMIN_ROLE_ID, $permission);
    }

    private function park(): int
    {
        $this->db()->delete($this->table('mageos_workflow_approval'));
        $workflow = $this->createWorkflow([
            'definition' => $this->approvalDefinition(['title' => 'Approve <i>the order']),
        ]);
        $this->seedOrder(4242);
        $executionId = (int) $this->seedExecution(
            (int) $workflow->getWorkflowId(),
            $workflow->getDefinition(),
            4242,
            1
        )->getExecutionId();
        $this->_objectManager->get(ExecuteConsumer::class)->process((string) $executionId);

        return $executionId;
    }
}

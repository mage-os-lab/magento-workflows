<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Test\Integration\Controller\Adminhtml;

use Magento\Framework\Acl\Builder;
use Magento\TestFramework\Bootstrap;
use Magento\TestFramework\TestCase\AbstractBackendController;
use MageOS\Workflows\Model\Suppression\PauseSwitch;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The workflow grid page renders under its real ACL resource, layout handle,
 * and routing. ACL has-access / no-access come from AbstractBackendController
 * via $uri/$resource.
 *
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class WorkflowGridTest extends AbstractBackendController
{
    use WorkflowEngineTestTrait;

    /**
     * @var string
     */
    protected $uri = 'backend/mageos_workflows/workflow/index';

    /**
     * @var string
     */
    protected $resource = 'MageOS_Workflows::view';

    public function testShowsTheListWithItsNumbers(): void
    {
        $this->createWorkflow(['triggerType' => 'manual', 'triggerRef' => '', 'definition' => [
            'schema' => 1, 'entry' => 's', 'steps' => ['s' => ['type' => 'stop']],
        ]]);
        $this->dispatch($this->uri);

        $this->assertSame(200, $this->getResponse()->getHttpResponseCode());
        $body = (string) $this->getResponse()->getBody();
        $this->assertStringContainsString('mageos_workflows_listing', $body);
        $this->assertStringContainsString('failed in the last 7 days', $body);
        $this->assertStringNotContainsString('Popular first workflows', $body);
    }

    /**
     * @param string[] $denied
     * @param string[] $offered mass actions
     */
    #[DataProvider('permissions')]
    public function testOffersOnlyWhatTheUserMayDo(array $denied, array $offered, string $decisions): void
    {
        $workflow = $this->createWorkflow(['triggerType' => 'manual', 'triggerRef' => '', 'definition' => [
            'schema' => 1, 'entry' => 's', 'steps' => ['s' => ['type' => 'stop']],
        ]]);
        $execution = $this->seedExecution((int) $workflow->getWorkflowId(), $workflow->getDefinition(), 1, 1);
        $this->db()->update($this->table('mageos_workflow_execution'), [
            'status' => 'waiting',
            'waiting_for' => 'approval',
        ], ['execution_id = ?' => $execution->getExecutionId()]);
        $acl = $this->_objectManager->get(Builder::class)->getAcl();
        foreach ($denied as $permission) {
            $acl->deny(Bootstrap::ADMIN_ROLE_ID, $permission);
        }
        $this->dispatch($this->uri);

        $body = str_replace('\\/', '/', (string) $this->getResponse()->getBody());
        preg_match_all('#mageos_workflows/workflow/(mass\w+)/#', $body, $found);
        $this->assertSame($offered, array_values(array_unique($found[1])));
        $this->assertStringContainsString($decisions, $body);
    }

    /**
     * @return array<string, array{string[], string[], string}>
     */
    public static function permissions(): array
    {
        $decide = 'MageOS_WorkflowsApprovals::approvals_decide';

        return [
            'everything' => [[], ['massEnable', 'massDisable', 'massDelete'], '<strong>1</strong> waits for a decision'],
            'turns on and off' => [
                ['MageOS_Workflows::manage'],
                ['massEnable', 'massDisable'],
                '<strong>1</strong> waits for a decision',
            ],
            'only looks' => [
                ['MageOS_Workflows::manage', 'MageOS_Workflows::enable', $decide],
                [],
                '<strong>1</strong> waits for a decision',
            ],
        ];
    }

    #[DataProvider('pause')]
    public function testSaysWhenAScheduledWorkflowStartsNext(bool $isPaused, string $next): void
    {
        $this->db()->delete($this->table('mageos_workflow'));
        $this->createWorkflow(['triggerType' => 'schedule', 'triggerRef' => '30 7 * * 1-5', 'definition' => [
            'schema' => 1, 'entry' => 's', 'steps' => ['s' => ['type' => 'stop']],
        ]]);
        $this->_objectManager->get(PauseSwitch::class)->setPaused($isPaused);
        $this->getRequest()->setQueryValue(['namespace' => 'mageos_workflows_listing']);
        $this->getRequest()->getHeaders()->addHeaderLine('X-Requested-With', 'XMLHttpRequest');
        $this->getRequest()->getHeaders()->addHeaderLine('Accept', 'application/json');
        $this->dispatch('backend/mui/index/render');
        $row = json_decode((string) $this->getResponse()->getBody(), true, 512, JSON_THROW_ON_ERROR)['items'][0];

        $this->assertSame('Every weekday at 7:30 AM', $row['trigger_ref']);
        $this->assertMatchesRegularExpression($next, $row['next_start']);
        $this->assertArrayHasKey('plain_language', $row);
        foreach (['definition', 'conditions_serialized', 'aggregation', 'fan_out', 'enabled_by_id'] as $field) {
            $this->assertArrayNotHasKey($field, $row);
        }
    }

    /**
     * @return array<string, array{bool, string}>
     */
    public static function pause(): array
    {
        return ['as planned' => [false, '/^Next: .+ 7:30\sAM$/u'], 'all are paused' => [true, '/^$/']];
    }

    public function testExplainsWorkflowsWhenThereIsNone(): void
    {
        $this->db()->delete($this->table('mageos_workflow'));
        $this->dispatch($this->uri);

        $body = (string) $this->getResponse()->getBody();
        $this->assertStringContainsString('Popular first workflows', $body);
        $this->assertStringNotContainsString('mageos_workflows_listing', $body);
    }
}

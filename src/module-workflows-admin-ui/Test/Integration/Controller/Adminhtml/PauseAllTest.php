<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Test\Integration\Controller\Adminhtml;

use Magento\Framework\FlagManager;
use Magento\TestFramework\TestCase\AbstractBackendController;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Api\DispatcherInterface;
use MageOS\Workflows\Model\Suppression\PauseSwitch;
use MageOS\Workflows\Setup\Patch\Data\MovePauseSetting;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;

/**
 * "Pause all workflows"
 *
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class PauseAllTest extends AbstractBackendController
{
    use WorkflowEngineTestTrait;

    /**
     * @var string
     */
    protected $uri = 'backend/mageos_workflows/workflow/pauseAll';

    /**
     * @var string
     */
    protected $resource = 'MageOS_Workflows::enable';

    /**
     * @var string
     */
    protected $httpMethod = 'POST';

    public function testNothingStartsUntilTheWorkflowsStartAgain(): void
    {
        $this->db()->delete($this->table('mageos_workflow_execution'));
        $workflow = $this->createWorkflow(['definition' => [
            'schema' => 1, 'entry' => 's', 'steps' => ['s' => ['type' => 'stop']],
        ]]);
        $workflowId = (int) $workflow->getWorkflowId();
        $this->seedExecution($workflowId, $workflow->getDefinition(), 1, 1);
        $dispatch = fn () => $this->om()->get(DispatcherInterface::class)
            ->dispatch($workflowId, ['entity_id' => random_int(100, 1000000), 'store_id' => 1]);

        $answer = $this->post($this->uri, ['paused' => 1]);
        self::assertSame([true, true], [$answer['ok'], $answer['paused']]);
        self::assertSame($this->_auth->getUser()->getUserName(), $answer['by']);
        self::assertSame(['going' => 1, 'retrying' => 0], $answer['openRuns']);
        self::assertNull($dispatch());

        self::assertFalse($this->post($this->uri, ['paused' => 0])['paused']);
        self::assertNotNull($dispatch());
    }

    /**
     * @magentoConfigFixture default/general/locale/timezone America/New_York
     */
    public function testTheListSaysSinceWhenAllArePaused(): void
    {
        $this->createWorkflow(['definition' => [
            'schema' => 1, 'entry' => 's', 'steps' => ['s' => ['type' => 'stop']],
        ]]);
        $this->om()->get(FlagManager::class)->saveFlag(PauseSwitch::FLAG, [
            'paused' => true, 'by' => 'Dora <b>', 'at' => '2026-12-24T22:58:00Z',
        ]);
        $this->dispatch('backend/mageos_workflows/workflow/index');
        $body = str_replace("\u{202f}", ' ', $this->getResponse()->getBody());

        self::assertStringContainsString('Dora &lt;b&gt; paused all workflows on Dec 24, 2026, 5:58 PM.', $body);
        self::assertStringContainsString('Start the workflows again', $body);
        self::assertStringNotContainsString('Pause all', $body);
    }

    public function testTheListOffersToPauseAll(): void
    {
        $this->createWorkflow(['definition' => [
            'schema' => 1, 'entry' => 's', 'steps' => ['s' => ['type' => 'stop']],
        ]]);
        $this->dispatch('backend/mageos_workflows/workflow/index');

        self::assertStringContainsString('Pause all', $this->getResponse()->getBody());
        self::assertStringNotContainsString('mageos-paused', $this->getResponse()->getBody());
    }

    public function testTheOpenRunsOfAllWorkflowsCanBeCancelled(): void
    {
        $this->db()->delete($this->table('mageos_workflow_execution'));
        $runs = [];
        foreach (['one', 'two'] as $name) {
            $workflow = $this->createWorkflow(['name' => $name, 'definition' => [
                'schema' => 1, 'entry' => 's', 'steps' => ['s' => ['type' => 'stop']],
            ]]);
            $runs[] = $this->seedExecution((int) $workflow->getWorkflowId(), $workflow->getDefinition(), 1, 1);
        }

        self::assertSame(
            ['ok' => true, 'cancelled' => 2],
            $this->post('backend/mageos_workflows/execution/cancelOpen', ['all' => 1])
        );
        foreach ($runs as $run) {
            self::assertSame(
                WorkflowExecutionInterface::STATUS_CANCELLED,
                $this->reloadExecution((int) $run->getExecutionId())->getStatus()
            );
        }
    }

    /**
     * @magentoConfigFixture default/general/locale/timezone America/New_York
     */
    public function testAPauseCanEndOnADay(): void
    {
        foreach (['2020-01-01', '2026-02-31', 'soon', gmdate('Y-m-d', time() - 86400)] as $date) {
            self::assertSame('Choose a day after today.', $this->post($this->uri, [
                'paused' => 1,
                'until' => $date,
            ])['error']);
        }
        self::assertFalse($this->om()->get(PauseSwitch::class)->isPaused());

        $answer = $this->post($this->uri, ['paused' => 1, 'until' => '2037-07-01']);
        self::assertSame([true, '2037-07-01T04:00:00Z'], [$answer['paused'], $answer['until']]);
    }

    public function testAnswersWhatIsMissing(): void
    {
        self::assertArrayHasKey('error', $this->post($this->uri, []));
    }

    public function testAShopThatWasPausedInTheConfigurationStaysPaused(): void
    {
        $path = 'mageos_workflows/general/suppress_all';
        $this->db()->insert(
            $this->table('core_config_data'),
            ['scope' => 'default', 'scope_id' => 0, 'path' => $path, 'value' => '1']
        );

        $this->om()->create(MovePauseSetting::class)->apply();

        $switch = $this->om()->create(PauseSwitch::class);
        self::assertTrue($switch->isPaused());
        self::assertSame('System', $switch->getState()['by']);
        self::assertSame(0, (int) $this->db()->fetchOne(
            'SELECT COUNT(*) FROM ' . $this->table('core_config_data') . ' WHERE path = ?',
            [$path]
        ));
    }

    /**
     * @param array<string, int|string> $params
     * @return array<string, mixed>
     */
    private function post(string $uri, array $params): array
    {
        $this->resetRequest();
        $this->_response = null;
        $this->getRequest()->setMethod('POST');
        $this->getRequest()->setPostValue($params);
        $this->dispatch($uri);

        return json_decode((string) $this->getResponse()->getBody(), true);
    }
}

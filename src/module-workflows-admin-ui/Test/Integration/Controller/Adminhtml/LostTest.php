<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Test\Integration\Controller\Adminhtml;

use Magento\TestFramework\TestCase\AbstractBackendController;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;

/**
 * "Run now" and "End" for runs that got stuck more than a day ago
 *
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class LostTest extends AbstractBackendController
{
    use WorkflowEngineTestTrait;

    /**
     * @var string
     */
    protected $uri = 'backend/mageos_workflows/execution/lost';

    /**
     * @var string
     */
    protected $resource = 'MageOS_Workflows::manual_run';

    /**
     * @var string
     */
    protected $httpMethod = 'POST';

    public function testEndsOneOrAllButOnlyOldRuns(): void
    {
        [$first, $second, $third, $recent] = $this->pendingRuns([90000, 90000, 90000, 60]);

        $this->decide(['decision' => 'end', 'execution_id' => $second]);
        self::assertSame([$second], $this->cancelled());

        $this->decide(['decision' => 'end', 'execution_id' => $recent]);
        self::assertSame([$second], $this->cancelled());

        $this->decide(['decision' => 'end']);
        self::assertSame([$first, $second, $third], $this->cancelled());
    }

    public function testDoesNothingWithoutADecision(): void
    {
        $this->pendingRuns([90000]);

        $this->decide([]);
        $this->decide(['decision' => 'x']);

        self::assertSame([], $this->cancelled());
        $this->assertRedirect(self::stringContains('mageos_workflows/workflow/index'));
    }

    /**
     * @param array<string, int|string> $params
     */
    private function decide(array $params): void
    {
        $this->resetRequest();
        $this->getRequest()->setMethod('POST');
        $this->getRequest()->setPostValue($params);
        $this->dispatch($this->uri);
    }

    /**
     * @param int[] $secondsAgo
     * @return int[] IDs
     */
    private function pendingRuns(array $secondsAgo): array
    {
        $this->db()->delete($this->table('mageos_workflow_execution'));
        $workflow = $this->createWorkflow(['triggerType' => 'manual', 'triggerRef' => '',
            'definition' => ['schema' => 1, 'entry' => 's', 'steps' => ['s' => ['type' => 'stop']]],
        ]);

        return array_map(function (int $seconds) use ($workflow): int {
            $id = (int) $this->seedExecution((int) $workflow->getWorkflowId(), $workflow->getDefinition(), 1, 1)
                ->getExecutionId();
            $this->db()->update(
                $this->table('mageos_workflow_execution'),
                ['queued_at' => $this->gmPast($seconds), 'triggered_at' => $this->gmPast($seconds)],
                ['execution_id = ?' => $id]
            );
            return $id;
        }, $secondsAgo);
    }

    /**
     * @return int[]
     */
    private function cancelled(): array
    {
        return array_map('intval', $this->db()->fetchCol(
            $this->db()->select()->from($this->table('mageos_workflow_execution'), 'execution_id')
                ->where('status = ?', 'cancelled')->order('execution_id')
        ));
    }
}

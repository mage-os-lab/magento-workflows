<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Test\Integration\Setup;

use Magento\Framework\Setup\Patch\PatchApplier;
use Magento\Framework\Setup\Patch\PatchHistory;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Cron\ResumeSweeper;
use MageOS\WorkflowsApprovals\Api\Data\ApprovalInterface;
use MageOS\WorkflowsApprovals\Test\Integration\_files\ApprovalTestTrait;
use MageOS\WorkflowsTriggersCore\Test\Integration\RunsWorkflows;
use PHPUnit\Framework\TestCase;

/**
 * The rows in before_upgrade.json were written by the version before packages like Sales got their own conditions. The
 * test stores only the columns of that version, so a new column has to be fine without a value.
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 * @magentoDataFixture Magento/Sales/_files/order.php
 */
class UpgradeTest extends TestCase
{
    use ApprovalTestTrait;
    use RunsWorkflows;

    private const DELAY = 1;
    private const DELAY_AT_THE_END = 2;
    private const WAIT = 3;
    private const APPROVAL = 4;
    private const FAILED = 5;
    private const COMMENT = 6;

    protected function setUp(): void
    {
        $this->holdQueue();
        $rows = json_decode(strtr(
            (string) file_get_contents(__DIR__ . '/_files/before_upgrade.json'),
            ['"@order@"' => (string) $this->seededOrder()->getId()]
        ));
        foreach ((array) $rows as $table => $records) {
            foreach ($records as $record) {
                $this->db()->insert($this->table($table), array_map(
                    static fn (mixed $value): mixed => is_scalar($value)
                        ? $value
                        : json_encode($value, JSON_UNESCAPED_SLASHES),
                    (array) $record
                ));
            }
        }
        $this->db()->delete($this->table('patch_list'), ['patch_name LIKE ?' => 'MageOS_Workflows%']);
        $applier = $this->om()->create(PatchApplier::class, [
            'patchHistory' => $this->om()->create(PatchHistory::class),
            'objectManager' => $this->om(),
        ]);
        foreach (['MageOS_Workflows', 'MageOS_WorkflowsTriggersCore', 'MageOS_WorkflowsSales'] as $module) {
            $applier->applyDataPatch($module);
        }
    }

    public function testWaitingRunsGoOn(): void
    {
        $columns = 'execution_id - 910000, waiting_for';
        self::assertSame(
            [1 => 'time', 2 => 'time', 3 => 'event', 4 => 'approval', 5 => null],
            $this->db()->fetchPairs(
                "SELECT $columns FROM {$this->table('mageos_workflow_execution')}"
                . ' WHERE execution_id > 910000 ORDER BY execution_id'
            )
        );
        self::assertSame(['sales_order'], $this->db()->fetchCol(
            "SELECT DISTINCT entity_type FROM {$this->table('mageos_workflow_execution')} WHERE execution_id > 910000"
        ));

        $order = $this->seededOrder();
        $order->addCommentToStatusHistory('Please hurry');
        $order->save();
        $this->work();
        $this->assertRun(self::WAIT, 'complete', ['complete', 'complete']);
        $comments = $this->runs(900000 + self::COMMENT);
        self::assertSame(['complete', 'Please hurry'], [$comments[0]['status'], $comments[0]['output']['value']]);

        $this->om()->get(ResumeSweeper::class)->execute();
        $this->work();
        $this->assertRun(self::DELAY, 'complete', ['complete', 'complete', 'complete', 'complete', 'complete']);
        $this->assertRun(self::DELAY_AT_THE_END, 'complete', ['complete', 'complete']);
        self::assertSame('holded', $this->seededOrder()->getState());

        $this->approvalService()->decide(
            $this->taskUuid(910000 + self::APPROVAL),
            ApprovalInterface::STATUS_APPROVED,
            null,
            ['amount' => 12],
            'admin',
            '1'
        );
        $this->work();
        $this->assertRun(self::APPROVAL, 'complete', ['complete', 'complete']);
        $this->assertRun(self::FAILED, 'failed', ['failed']);

        $comments = implode("\n", $this->db()->fetchCol(
            'SELECT comment FROM ' . $this->table('sales_order_status_history') . ' WHERE parent_id = ?',
            [$order->getId()]
        ));
        // The stored question declares a number, even though its key is "amount".
        foreach (['Somebody wrote Please hurry', 'After 100000001', 'Approved 12 by '] as $text) {
            self::assertSame(1, substr_count($comments, $text), $text . ' in ' . $comments);
        }
    }

    public function testOldWorkflowsCanBeSavedAgain(): void
    {
        $workflows = $this->om()->get(WorkflowRepositoryInterface::class);
        foreach ([self::DELAY, self::DELAY_AT_THE_END, self::WAIT, self::APPROVAL, self::COMMENT] as $number) {
            $workflow = $workflows->getById(900000 + $number);
            $stored = $workflow->getDefinition() . $workflow->getConditionsSerialized();
            self::assertDoesNotMatchRegularExpression('~MageOS\\\\+Workflows\\\\+Model~', $stored);
            $workflows->save($workflow->setName('Changed ' . $number));
            self::assertSame('Changed ' . $number, $this->reloadWorkflow(900000 + $number)->getName());
        }
    }

    /**
     * @param string[] $steps
     */
    private function assertRun(int $number, string $status, array $steps): void
    {
        self::assertSame([$status, $steps], $this->outcome(900000 + $number), (string) $number);
    }
}

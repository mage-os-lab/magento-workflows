<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

use Magento\Framework\App\Config\Storage\WriterInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\MessageQueue\PublisherInterface;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\DispatcherInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Cron\ResumeSweeper;
use MageOS\Workflows\Model\Queue\ExecuteConsumer;
use MageOS\Workflows\Model\Queue\LostRuns;
use MageOS\Workflows\Model\Suppression\PauseSwitch;
use MageOS\WorkflowsApprovals\Model\ApprovalService;

// Run this same file on both sides of setup:upgrade, with cron and consumers stopped.
$folder = $argv[1] ?? '';
$stage = $argv[2] ?? '';
if (PHP_SAPI !== 'cli'
    || !is_file($folder . '/var/workflows-test-shop')
    || !in_array($stage, ['before', 'after'], true)
) {
    throw new InvalidArgumentException('Use upgrade.php <disposable shop folder> before|after. See README.md.');
}
require $folder . '/app/bootstrap.php';
require __DIR__ . '/Shop.php';

$shop = new Shop();
$shop->assert((bool) $shop->om->get(DeploymentConfig::class)->get('queue/amqp/host'), 'Use a dedicated RabbitMQ vhost.');
$shop->assert(class_exists(LostRuns::class) === ($stage === 'after'), 'Check the installed Workflows revision.');
$cases = [
    'recent' => null,
    'old' => null,
    'delay' => ['type' => 'delay', 'config' => ['duration' => 'PT1H'], 'next' => 'note'],
    'approval' => [
        'type' => 'approval', 'config' => ['title' => 'Check this order', 'timeout' => 'P1D'],
        'on_approved' => 'note', 'on_rejected' => null, 'on_timeout' => null,
    ],
];
if ($stage === 'before') {
    $shop->assert($shop->number('SELECT COUNT(*) FROM {mageos_workflow_execution}') === 0, 'Use an empty shop.');
    $shop->assert($shop->number('SELECT COUNT(*) FROM {mageos_workflow} WHERE status <> 0') === 0, 'Use an empty shop.');
    foreach ($cases as $case => $first) {
        $order = $shop->order();
        $name = 'Upgrade ' . $case;
        $steps = ['note' => [
            'type' => 'action', 'action' => 'order.add_comment', 'config' => ['comment' => $name], 'next' => null,
        ]];
        if ($first) {
            $steps['wait'] = $first;
        }
        $workflow = $shop->om->create(WorkflowInterface::class)
            ->setName($name)->setEntityType('sales_order')->setStatus(WorkflowInterface::STATUS_ENABLED)
            ->setTriggerType(WorkflowInterface::TRIGGER_TYPE_MANUAL)->setTriggerRef('')
            ->setDefinition(json_encode([
                'schema' => 4, 'entry' => $first ? 'wait' : 'note', 'steps' => $steps,
            ], JSON_THROW_ON_ERROR));
        $shop->om->get(WorkflowRepositoryInterface::class)->save($workflow);
        $run = $shop->om->get(DispatcherInterface::class)->dispatch(
            (int) $workflow->getWorkflowId(),
            ['entity_id' => (int) $order->getId(), 'store_id' => 1],
            WorkflowInterface::TRIGGER_TYPE_MANUAL
        );
        $shop->assert($run !== null, 'Could not start ' . $name);
        $id = (int) $run->getExecutionId();
        if ($first) {
            // The old publisher sends to MySQL. Drive its actual handler to park these two runs.
            $shop->om->get(ExecuteConsumer::class)->process((string) $id);
        } else {
            // Old installations have no queued_at. Recovery must use the original trigger time.
            $shop->sql('UPDATE {mageos_workflow_execution} SET triggered_at = ? WHERE execution_id = ?', [
                gmdate('Y-m-d H:i:s', time() - ($case === 'old' ? 90000 : 1200)), $id,
            ]);
        }
    }
}

$ids = [];
$orders = [];
foreach ($cases as $case => $first) {
    $query = ' FROM {mageos_workflow_execution} e JOIN {mageos_workflow} w USING (workflow_id) WHERE w.name = ?';
    $bind = ['Upgrade ' . $case];
    $shop->assert($shop->number('SELECT COUNT(*)' . $query, $bind) === 1, 'Expected one run for ' . $case);
    $ids[$case] = $shop->number('SELECT e.execution_id' . $query, $bind);
    $orders[$case] = $shop->number('SELECT e.entity_id' . $query, $bind);
    $expected = $first ? 'waiting' : 'pending';
    $shop->assert($shop->value('SELECT e.status' . $query, $bind) === $expected, $case . ' must be ' . $expected);
    if ($stage === 'before') {
        $shop->assert($shop->number(
            "SELECT COUNT(*) FROM {queue_message} m JOIN {queue_message_status} s ON s.message_id = m.id
             WHERE m.topic_name = 'mageos.workflow.execute' AND s.status = 2 AND m.body = ?",
            [json_encode((string) $ids[$case], JSON_THROW_ON_ERROR)]
        ) === 1, 'Expected a database delivery for ' . $case);
    }
}
$approval = $shop->value(
    "SELECT uuid FROM {mageos_workflow_approval} WHERE execution_id = ? AND status = 'open'",
    [$ids['approval']]
);
$shop->assert((bool) $approval, 'Missing the open approval.');
if ($stage === 'before') {
    $shop->om->get(WriterInterface::class)->save('mageos_workflows/general/suppress_all', '1');
    fwrite(STDOUT, "Two pending runs, a delay and an open approval. Upgrade this shop and run the after stage.\n");
    return;
}

// A consumer can stop its process without reporting an error when it sees a configuration change.
$finished = false;
register_shutdown_function(static function () use (&$finished): void {
    if (!$finished && error_get_last() === null) {
        throw new RuntimeException('The consumer stopped before the upgrade checks finished.');
    }
});

$pause = $shop->om->get(PauseSwitch::class);
$shop->assert($pause->isPaused(), 'The upgrade lost the shop pause.');
$pause->setPaused(false);
$sweeper = $shop->om->get(ResumeSweeper::class);
$sweeper->execute();
$shop->deliver();

$check = static function (string $case, string $status) use ($shop, $ids, $orders): void {
    $shop->assert($shop->value(
        'SELECT status FROM {mageos_workflow_execution} WHERE execution_id = ?', [$ids[$case]]
    ) === $status, $case . ' must be ' . $status);
    $count = $shop->number(
        'SELECT COUNT(*) FROM {sales_order_status_history} WHERE parent_id = ? AND comment = ?',
        [$orders[$case], 'Upgrade ' . $case]
    );
    $shop->assert($count === ($status === 'complete' ? 1 : 0), $case . ' wrote ' . $count . ' order comments.');
};
$check('recent', 'complete');
$check('old', 'pending');
$check('delay', 'waiting');
$check('approval', 'waiting');
$lost = $shop->om->get(LostRuns::class);
$shop->assert($lost->countOld() === 1, 'An old run must be visible for a decision.');
$shop->assert($lost->start($ids['old']), 'The merchant could not start the old run.');
$shop->assert(!$lost->start($ids['old']), 'The same decision was accepted twice.');
$shop->sql(
    "UPDATE {mageos_workflow_execution_step} SET resume_at = '2020-01-01' WHERE status = 'waiting' AND execution_id = ?",
    [$ids['delay']]
);
$shop->om->get(ApprovalService::class)->decide((string) $approval, 'approved', null, [], 'admin', '1');
$sweeper->execute();
$shop->deliver();
foreach ($ids as $case => $id) {
    $check($case, 'complete');
    // Simulate the original database delivery arriving after recovery.
    $shop->om->get(PublisherInterface::class)->publish('mageos.workflow.execute', (string) $id);
}
$shop->deliver();
foreach (array_keys($cases) as $case) {
    $check($case, 'complete');
}
$shop->assert($lost->countOld() === 0, 'A completed run is still offered for recovery.');
fwrite(STDOUT, "Four completed runs. Each order has one comment after duplicate delivery.\n");
$finished = true;

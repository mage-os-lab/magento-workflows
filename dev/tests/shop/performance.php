<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);


/**
 * php dev/tests/shop/performance.php --shop=<disposable shop folder>
 * See README.md. Creates real products, orders and history. No other consumer may be running.
 */

use Magento\Framework\App\ResourceConnection;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\Aggregation\AggregationConfig;
use MageOS\Workflows\Model\Aggregation\WindowKeyCalculator;
use MageOS\Workflows\Model\Suppression\WorkflowSuppression;
use MageOS\WorkflowsAdminUi\Model\ResourceModel\Workflow\Grid\Collection as Workflows;
use MageOS\WorkflowsAdminUi\Model\ResourceModel\WorkflowExecution\Grid\Collection as Runs;
use MageOS\WorkflowsTriggersCore\Service\EventPublisher;

$folder = getopt('', ['shop:'])['shop'] ?? '';
if (!is_string($folder) || $folder === '' || !is_file($folder . '/var/workflows-test-shop')) {
    throw new InvalidArgumentException('Use --shop=<disposable shop made by install.sh>. This creates real orders.');
}
require $folder . '/app/bootstrap.php';
require __DIR__ . '/Shop.php';

$shop = new Shop();
$shop->assert(
    !$shop->number('SELECT COUNT(*) FROM {mageos_workflow}')
    && !$shop->number('SELECT COUNT(*) FROM {async_event_subscriber} WHERE status = 1'),
    'Use a shop without workflows or active subscriptions.'
);
$resource = $shop->om->get(ResourceConnection::class);
$db = $resource->getConnection();
$profiler = $db->getProfiler();
$measurements = [];

// A consumer can stop its process without an error, for instance when the configuration changes.
$finished = false;
register_shutdown_function(static function () use (&$finished): void {
    if (!$finished) {
        echo "Performance checks did not finish.\n";
        exit(1);
    }
});

// Report the median of five warm samples. Never depend on machine speed for a pass.
$measure = static function (string $name, callable $work) use ($profiler, &$measurements): mixed {
    $profiler->clear();
    $profiler->setEnabled(true);
    $start = hrtime(true);
    try {
        $result = $work();
        $elapsed = (hrtime(true) - $start) / 1e6;
        $profiles = $profiler->getQueryProfiles() ?: [];
        $queries = count($profiles);
        $workflow = count(array_filter(
            $profiles,
            static fn ($p): bool => (bool) preg_match('/async_event_subscriber|mageos_workflow/i', $p->getQuery())
        ));
        $measurements[$name][] = [$elapsed, $queries, $workflow];
        return $result;
    } finally {
        $profiler->setEnabled(false);
        $profiler->clear();
    }
};
$report = static function (string $name) use (&$measurements): int {
    $samples = array_slice($measurements[$name], 1);
    $median = [];
    foreach ([0, 1, 2] as $i) {
        $values = array_column($samples, $i);
        sort($values);
        $median[] = $values[2];
    }
    printf("%-34s %9.2f ms  %5d SQL statements  %4d on subscriptions/workflows\n", $name, ...$median);
    return $median[1];
};

// Reuse the same services, product and order value. Change only the workflow between scenarios.
$shop->deliver();
$product = $shop->product(['price' => 150]);
$repository = $shop->om->get(WorkflowRepositoryInterface::class);
$rule = json_decode(file_get_contents(__DIR__ . '/large-orders.json'), true, 512, JSON_THROW_ON_ERROR);
$conditions = json_decode($rule['conditions_serialized'], true, 512, JSON_THROW_ON_ERROR);
$id = 0;
try {
    foreach (['none' => '', 'miss' => 'skipped', 'match' => 'complete', 'disabled' => ''] as $name => $expected) {
        if ($name === 'miss') {
            $id = $shop->otherWorkflow('Profile orders', 'sales.order.created', 'order.add_comment', ['comment' => 'Checked']);
            $conditions['conditions'][0]['value'] = '300';
            $repository->save($repository->getById($id)->setConditionsSerialized(json_encode($conditions, JSON_THROW_ON_ERROR)));
        } elseif ($name === 'match') {
            $repository->save($repository->getById($id)->setConditionsSerialized($rule['conditions_serialized']));
        } elseif ($name === 'disabled') {
            $repository->save($repository->getById($id)->setStatus(WorkflowInterface::STATUS_DISABLED));
        }
        for ($i = 0; $i < 6; $i++) {
            $order = $measure("Checkout / $name", fn () => $shop->order(150, ['product' => $product]));
            $measure("Delivery / $name", $shop->deliver(...));
            $status = $shop->value(
                'SELECT GROUP_CONCAT(status) FROM {mageos_workflow_execution} WHERE workflow_id = ? AND entity_id = ?',
                [$id, $order->getId()]
            );
            $shop->assert((string) $status === $expected, "Wrong number or status of runs after $name");
            if ($expected === 'complete') {
                $shop->assertComment($order, 'Checked');
            }
        }
        $report("Checkout / $name");
        $report("Delivery / $name");
    }
} finally {
    $shop->remove();
}

// Each sample includes the first lookup in a fresh calculator and 24 more events in the same minute.
$name = 'Monthly digest / 25 events';
$minute = gmmktime(15, 43, 0, 7, 4, 2026);
for ($i = 0; $i < 6; $i++) {
    $calculator = $shop->om->create(WindowKeyCalculator::class);
    $measure($name, static function () use ($calculator, $minute, $shop): void {
        for ($second = 0; $second < 25; $second++) {
            $config = AggregationConfig::fromJson(
                '{"mode":"window","window":{"type":"schedule","cron":"0 9 1 * *","timezone":"Europe/London"}}'
            );
            $window = $calculator->resolve($config, $minute + $second);
            $shop->assert(
                $window['window_key'] === '2026-07-01T09:00:00+01:00'
                && $window['flush_due_at'] === '2026-08-01 08:00:00',
                'An imported record missed the July digest'
            );
        }
    });
}
$shop->assert($report($name) === 0, 'Resolving a digest schedule queried the database');

// Insert fixtures in batches without running business logic. Roll them back even on failure.
$db->beginTransaction();
try {
    $event = 'quote.abandoned';
    $rows = [];
    for ($i = 1; $i <= 1000; $i++) {
        $rows[] = [
            'name' => "Cart $i", 'trigger_type' => 'event', 'trigger_ref' => $event, 'entity_type' => 'quote', 'status' => 1,
            'definition' => json_encode([
                'schema' => 5, 'entry' => 'log', 'steps' => [
                    'log' => ['type' => 'action', 'action' => 'flow.log', 'config' => ['message' => str_repeat('x', 1000) . $i]],
                ],
                'trigger_config' => ['hours' => 1 + $i % 3],
            ], JSON_THROW_ON_ERROR),
        ];
    }
    foreach (array_chunk($rows, 100) as $chunk) {
        $db->insertMultiple($resource->getTableName('mageos_workflow'), $chunk);
    }
    $ids = $db->fetchCol($db->select()->from($resource->getTableName('mageos_workflow'), ['workflow_id']));
    foreach (array_chunk($ids, 50) as $chunk) {
        $subscriptions = $runs = [];
        foreach ($chunk as $id) {
            $subscriptions[] = [
                'event_name' => $event, 'recipient_url' => "workflow:$id", 'status' => 1,
                'metadata' => '{}', 'verification_token' => 'fixture',
            ];
            for ($n = 1; $n <= 20; $n++) {
                $runs[] = [
                    'workflow_id' => $id, 'workflow_version' => 1, 'uuid' => bin2hex(random_bytes(16)),
                    'entity_id' => $n, 'entity_type' => 'quote', 'store_id' => 1, 'status' => 'complete',
                    'definition_snapshot' => '{}', 'context' => '{}',
                ];
            }
        }
        $db->insertMultiple($resource->getTableName('async_event_subscriber'), $subscriptions);
        $db->insertMultiple($resource->getTableName('mageos_workflow_execution'), $runs);
    }

    $publisher = $shop->om->get(EventPublisher::class);
    for ($i = 0; $i < 6; $i++) {
        $ages = $measure('1,000 subscriptions / ages', fn () => $publisher->getWantedNumbers($event));
        sort($ages);
        $shop->assert($ages === [1, 2, 3], 'Wrong cart ages');
        $used = $measure('1,000 subscriptions / import', fn () => WorkflowSuppression::scope(
            fn () => $publisher->isUsed($event)
        ));
        $shop->assert(!$used, 'No digest requested suppressed events');
    }
    $report('1,000 subscriptions / ages');
    $report('1,000 subscriptions / import');

    foreach ([Workflows::class => 'workflow_id', Runs::class => 'execution_id'] as $class => $column) {
        $counts = [];
        foreach ([1, 20, 100] as $size) {
            $name = ($class === Workflows::class ? 'Workflows' : 'Runs') . " / page of $size";
            for ($i = 0; $i < 6; $i++) {
                [$total, $items] = $measure($name, static function () use ($shop, $class, $column, $size): array {
                    $grid = $shop->om->create($class);
                    $grid->setOrder($column, 'DESC')->setCurPage(2)->setPageSize($size);
                    return [$grid->getSize(), $grid->getItems()];
                });
                $shop->assert($total >= ($class === Workflows::class ? 1000 : 20000), "Incorrect $name total");
                $shop->assert(count($items) === $size, "Incorrect $name page size");
                foreach ($items as $item) {
                    if ($class === Runs::class) {
                        $shop->assert(!$item->hasData('context') && !$item->hasData('definition_snapshot'), 'Loaded run data');
                    } else {
                        $shop->assert((int) $item->getData('runs') === 20, 'Incorrect weekly count');
                    }
                }
            }
            $counts[] = $report($name);
        }
        $shop->assert(count(array_unique($counts)) === 1, "$name query count changed with page size");
    }
} finally {
    $db->rollBack();
}
$finished = true;

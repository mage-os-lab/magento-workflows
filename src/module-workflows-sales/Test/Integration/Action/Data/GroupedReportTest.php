<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Test\Integration\Action\Data;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\ValidatorException;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Engine\Executor;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Model\Lifecycle\IncompleteWorkflowException;
use MageOS\Workflows\Model\Lifecycle\WorkflowLifecycle;
use MageOS\Workflows\Model\Search\RecordSearch;
use MageOS\Workflows\Model\Variable\VariableCatalog;
use MageOS\Workflows\Model\WorkflowExecution;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;
use PHPUnit\Framework\TestCase;

/**
 * @magentoDbIsolation enabled
 */
class GroupedReportTest extends TestCase
{
    use WorkflowEngineTestTrait;

    private const RANGE = ['period' => 'custom', 'from' => '2024-03-30', 'to' => '2024-04-01'];

    private int $store;
    private int $website;
    private string $currency;
    private \DateTimeZone $zone;
    private ExecutionContext $context;

    protected function setUp(): void
    {
        $store = $this->om()->get(StoreManagerInterface::class)->getDefaultStoreView();
        $this->store = (int) $store->getId();
        $this->website = (int) $store->getWebsiteId();
        $this->zone = $this->om()->get(RecordSearch::class)->getTimezone([$this->website]);
        $this->currency = (string) $this->om()->get(ScopeConfigInterface::class)->getValue('currency/options/base');
        $this->context = new ExecutionContext($this->om()->create(WorkflowExecution::class), simulation: true);
        $this->context->setPreviewWebsites([$this->website]);
    }

    private function queryDefinition(array $changes = []): array
    {
        $config = $changes + [
            'report_mode' => 'query',
            'query' => 'FROM sales SHOW total_sales SINCE 2024-03-30 UNTIL 2024-04-01',
        ];
        return ['schema' => 5, 'entry' => 'get', 'steps' => [
            'get' => ['type' => 'action', 'action' => 'data.sales_report', 'next' => 'repeat', 'config' => $config],
            'repeat' => ['type' => 'action', 'action' => 'data.sales_report', 'next' => null, 'config' => $config],
        ]];
    }

    public function testTheTrialUsesTheProposedWebsitesAndARejectedChangeStaysInTheDraft(): void
    {
        $this->order('base', 10, 'card', [
            'store_id' => 0, 'base_currency_code' => $this->foreign(), 'base_to_global_rate' => 0,
        ]);
        $workflow = $this->createWorkflow([
            'definition' => $this->queryDefinition(), 'websiteIds' => [$this->website],
        ]);
        $id = (int) $workflow->getWorkflowId();
        $repo = $this->om()->get(WorkflowRepositoryInterface::class);
        $lifecycle = $this->om()->get(WorkflowLifecycle::class);
        $lifecycle->saveDraft($id, ['website_ids' => []]);
        self::assertTrue($lifecycle->hasDraft($id));
        try {
            $lifecycle->apply($id);
            self::fail('Applying the widened scope should have failed.');
        } catch (IncompleteWorkflowException $e) {
            self::assertStringContainsString('exchange rate', $e->getMessage());
            self::assertSame(['get', 'repeat'], array_map(fn ($message) => $message->getStepKey(), $e->getMessages()));
            self::assertSame('query', $e->getMessages()[0]->getField());
            self::assertStringNotContainsString('WF-Report-base', $e->getMessage());
        }
        self::assertTrue($lifecycle->hasDraft($id));
        self::assertSame([$this->website], array_map('intval', $repo->getById($id)->getWebsiteIds()));
    }

    public function testTurningOnRunsDuplicateReportsOnceAndTurningOffNeverReadsOrders(): void
    {
        $workflow = $this->createWorkflow([
            'definition' => $this->queryDefinition(), 'status' => WorkflowInterface::STATUS_DISABLED,
        ]);
        $repo = $this->om()->get(WorkflowRepositoryInterface::class);
        $workflow->setStatus(WorkflowInterface::STATUS_ENABLED);
        $this->order('sorted', 10, 'card');
        self::assertSame(1, $this->reportReads(fn () => $repo->save($workflow)));
        $workflow->setName('Renamed report');
        self::assertSame(0, $this->reportReads(fn () => $repo->save($workflow)));
        $id = (int) $workflow->getWorkflowId();
        $lifecycle = $this->om()->get(WorkflowLifecycle::class);
        self::assertSame(0, $this->reportReads(fn () => $lifecycle->saveDraft($id, ['website_ids' => [$this->website]])));
        self::assertSame(1, $this->reportReads(fn () => $lifecycle->apply($id)));
        self::assertFalse($lifecycle->hasDraft($id));
        self::assertSame(0, $this->reportReads(fn () => $lifecycle->disable($id)));
    }

    public function testTheTrialNeverExpandsAFilterThatNeedsTheTriggerRecord(): void
    {
        $this->order('unrelated', 10, 'card', ['base_currency_code' => $this->foreign(), 'base_to_global_rate' => 0]);
        $conditions = json_encode(['conditions' => [[
            'attribute' => 'base_grand_total', 'operator' => '>=', 'value' => '{{ trigger.grand_total }}',
        ]]], JSON_THROW_ON_ERROR);
        self::assertSame(0, $this->reportReads(fn () => $this->createWorkflow([
            'definition' => $this->queryDefinition(['conditions' => $conditions]),
        ])));
        self::assertSame(0, $this->reportReads(fn () => $this->createWorkflow([
            'definition' => $this->queryDefinition(['report_mode' => 'fields'] + self::RANGE),
        ])));
    }

    public function testInvalidSyntaxStopsBeforeTheTrialAndMissingRatesBlockTheRepositorySave(): void
    {
        try {
            $this->reportReads(fn () => $this->createWorkflow([
                'definition' => $this->queryDefinition(['query' => 'FROM sales SHOW nonexistent SINCE today']),
            ]));
            self::fail('Invalid measure must prevent activation.');
        } catch (ValidatorException $e) {
            self::assertStringContainsString('SHOW', $e->getMessage());
        }
        self::assertSame(0, $this->countReads());
        $this->order('problem', 20, 'card', ['base_currency_code' => $this->foreign(), 'base_to_global_rate' => 0]);
        $workflow = $this->createWorkflow([
            'definition' => $this->queryDefinition(), 'status' => WorkflowInterface::STATUS_DISABLED,
        ]);
        $repo = $this->om()->get(WorkflowRepositoryInterface::class);
        $workflow->setStatus(WorkflowInterface::STATUS_ENABLED);
        try {
            $repo->save($workflow);
            self::fail('The repository must also test the query.');
        } catch (ValidatorException $e) {
            self::assertStringContainsString('exchange rate', $e->getMessage());
        }
        self::assertSame(WorkflowInterface::STATUS_DISABLED, $repo->getById($workflow->getWorkflowId())->getStatus());
    }

    private function reportReads(\Closure $operation): int
    {
        $profiler = $this->db()->getProfiler();
        $enabled = $profiler->getEnabled();
        $profiler->clear();
        $profiler->setEnabled(true);
        try {
            $operation();
        } finally {
            $profiler->setEnabled($enabled);
        }
        return $this->countReads();
    }

    private function countReads(): int
    {
        $queries = $this->db()->getProfiler()->getQueryProfiles(\Zend_Db_Profiler::SELECT) ?: [];
        return count(array_filter($queries, static fn (\Zend_Db_Profiler_Query $query): bool =>
            str_contains($query->getQuery(), 'sales_order') && str_contains($query->getQuery(), 'group_key')));
    }

    public function testRemovingAColumnCannotPublishAZeroTotal(): void
    {
        $definition = $this->queryDefinition(['query' => 'FROM sales SHOW orders SINCE today']);
        $definition['steps']['repeat'] = [
            'type' => 'action', 'action' => 'flow.sum', 'next' => null,
            'config' => ['list' => 'steps.get.items', 'field' => 'total_sales'],
        ];
        $lifecycle = $this->om()->get(WorkflowLifecycle::class);
        $id = $lifecycle->saveDraft(null, [
            'name' => 'Sales total', 'trigger_type' => 'event', 'trigger_ref' => 'sales.order.created',
            'entity_type' => 'sales_order', 'definition' => json_encode($definition, JSON_THROW_ON_ERROR),
        ]);
        $errors = $lifecycle->getMessages($id);
        self::assertCount(1, $errors);
        self::assertSame('RESULT_FIELD_MISSING', $errors[0]->getCode());
        self::assertSame('repeat', $errors[0]->getStepKey());
        self::assertSame('field', $errors[0]->getField());
        self::assertSame(0, $this->reportReads(fn () => $lifecycle->getMessages($id)));
        $definition['steps']['get']['config']['query'] = 'FROM sales SHOW orders, total_sales SINCE today';
        $lifecycle->saveDraft($id, ['definition' => json_encode($definition, JSON_THROW_ON_ERROR)]);
        self::assertSame([], $lifecycle->getMessages($id));
        $definition['steps']['get']['config']['query'] = 'FROM sales SHOW total_sales AS turnover SINCE today';
        $lifecycle->saveDraft($id, ['definition' => json_encode($definition, JSON_THROW_ON_ERROR)]);
        self::assertSame('RESULT_FIELD_MISSING', $lifecycle->getMessages($id)[0]->getCode());
        $definition['steps']['repeat']['config']['field'] = 'turnover';
        $lifecycle->saveDraft($id, ['definition' => json_encode($definition, JSON_THROW_ON_ERROR)]);
        self::assertSame([], $lifecycle->getMessages($id));
        $lifecycle->apply($id, true);
        self::assertSame(WorkflowInterface::STATUS_ENABLED, $lifecycle->getState($id)['status']);
    }

    public function testOnlySelectedReportColumnsAreOfferedToLaterSteps(): void
    {
        $definition = Definition::fromArray(['schema' => 5, 'entry' => 'get', 'steps' => [
            'get' => ['type' => 'action', 'action' => 'data.sales_report', 'next' => 'log', 'config' => [
                'report_mode' => 'query', 'query' => 'FROM sales SHOW total_sales, customers GROUP BY day DURING last_month',
            ]],
            'log' => ['type' => 'action', 'action' => 'flow.log', 'next' => null],
        ]]);
        $catalog = $this->om()->get(VariableCatalog::class);
        $variables = array_column($catalog->getStepVariables($definition, 'log', [], []), null, 'path');
        self::assertSame(['day', 'label', 'total_sales', 'customers'], $variables['steps.get.items']['columns']);
        self::assertArrayHasKey('steps.get.first.total_sales', $variables);
        self::assertArrayNotHasKey('steps.get.first.revenue', $variables);
    }

    public function testTheClockAndQueryShareOneWebsiteLookup(): void
    {
        $workflow = $this->insertWorkflowRow([]);
        $ctx = new ExecutionContext($this->om()->create(WorkflowExecution::class)->setWorkflowId($workflow));
        $action = $this->om()->get(ActionPool::class)->get('data.sales_report');
        $profiler = $this->db()->getProfiler();
        $enabled = $profiler->getEnabled();
        $profiler->clear()->setEnabled(true);
        try {
            $result = $action->execute($ctx, ['report_mode' => 'query',
                'query' => 'FROM sales SHOW total_sales TIMESERIES day DURING last_7_days']);
        } finally {
            $profiler->setEnabled($enabled);
        }
        self::assertFalse($result->isFailure(), (string) $result->getError());
        $queries = $profiler->getQueryProfiles(\Zend_Db_Profiler::SELECT) ?: [];
        foreach (['mageos_workflow_website', 'sales_order'] as $name) {
            self::assertCount(1, array_filter($queries, static fn (\Zend_Db_Profiler_Query $query): bool =>
                str_contains($query->getQuery(), $name)));
        }
    }

    public function testTotalUsesTheWholePeriodAndHonorsBothSetsOfFilters(): void
    {
        $this->order('first', 10, 'card', ['base_total_refunded' => 2]);
        $this->order('next', 20, 'card', ['base_currency_code' => $this->foreign(), 'base_to_global_rate' => 2]);
        $this->order('small', 4, 'card');
        $this->order('other', 70, 'bank');
        $this->order('away', 150, 'card', ['store_id' => 0]);
        $this->order('void', 270, 'card', ['state' => 'canceled']);
        $get = $this->om()->get(ActionPool::class)->get('data.sales_report');
        $config = [
            'report_mode' => 'query',
            'query' => 'FROM sales SHOW total_sales, customers, orders WHERE base_grand_total >= 10 '
                . 'SINCE 2024-03-30 UNTIL 2024-04-01',
            'conditions' => '{"conditions":[{"attribute":"payment_method","operator":"==","value":"card"}]}',
        ];
        self::assertSame([], $get->findConfigProblems($config));
        self::assertSame(['total_sales', 'customers', 'orders'], array_keys($get->getConfiguredRecordFields($config)));
        $result = $get->simulate($this->context, $config);
        self::assertFalse($result->isFailure(), (string) $result->getError());
        $report = $result->getOutput();
        self::assertSame([['total_sales' => '48.00', 'customers' => 0, 'orders' => 2]], $report['items']);
        self::assertSame(1, $report['count']);
        self::assertSame($this->currency, $report['currency']);

        $config['query'] = 'FROM sales SHOW orders SINCE 2011-01-01 UNTIL 2011-01-03';
        self::assertSame([['orders' => 0]], $get->execute($this->context, $config)->getOutput()['items']);
        $config['query'] = 'FROM sales SHOW orders GROUP BY day SINCE 2011-01-01 UNTIL 2011-01-03';
        self::assertSame([], $get->execute($this->context, $config)->getOutput()['items']);
    }

    public function testHavingAndOffsetReturnAStablePageWithCompleteCounts(): void
    {
        $this->order('one', 5, 'bank');
        $this->order('two', 5, 'bank');
        $this->order('three', 10, 'card');
        $this->order('four', 9, 'cash');
        $this->order('five', 3, 'other');
        $get = $this->om()->get(ActionPool::class)->get('data.sales_report');
        $query = 'FROM sales SHOW total_sales, orders GROUP BY payment_method '
            . 'HAVING total_sales >= 9.00 AND orders > 0 SINCE 2024-03-30 UNTIL 2024-04-01 '
            . 'ORDER BY total_sales DESC LIMIT 1 OFFSET ';
        foreach ([0 => ['bank'], 1 => ['card'], 2 => ['cash'], 3 => [], 10000 => []] as $skip => $names) {
            $result = $get->simulate($this->context, ['report_mode' => 'query', 'query' => $query . $skip]);
            self::assertFalse($result->isFailure(), (string) $result->getError());
            $output = $result->getOutput();
            self::assertSame($names, array_column($output['items'], 'payment_method'));
            self::assertSame(3, $output['total']);
            self::assertSame($skip < 2, $output['has_more']);
        }
        $named = 'FROM sales SHOW total_sales AS turnover, orders AS purchases GROUP BY payment_method '
            . 'HAVING turnover >= 9 AND purchases > 0 SINCE 2024-03-30 UNTIL 2024-04-01 '
            . 'ORDER BY turnover DESC LIMIT 1 OFFSET 1';
        $output = $get->execute($this->context, ['report_mode' => 'query', 'query' => $named])->getOutput();
        self::assertSame('card', $output['items'][0]['payment_method']);
        self::assertSame(['payment_method', 'label', 'turnover', 'purchases'], array_keys($output['items'][0]));
        $plain = 'FROM sales SHOW orders GROUP BY payment_method SINCE 2024-03-30 UNTIL 2024-04-01 '
            . 'ORDER BY payment_method ASC LIMIT 2 OFFSET 1';
        $profiler = $this->db()->getProfiler();
        $enabled = $profiler->getEnabled();
        $profiler->clear()->setEnabled(true);
        try {
            $rows = $get->execute($this->context, ['report_mode' => 'query', 'query' => $plain])->getOutput();
        } finally {
            $profiler->setEnabled($enabled);
        }
        $queries = $profiler->getQueryProfiles(\Zend_Db_Profiler::SELECT) ?: [];
        self::assertCount(1, array_filter($queries, static fn (\Zend_Db_Profiler_Query $query): bool =>
            str_contains($query->getQuery(), 'sales_order')));
        self::assertSame(['card', 'cash'], array_column($rows['items'], 'payment_method'));
        self::assertSame(4, $rows['total']);
        self::assertTrue($rows['has_more']);
        $pastEnd = str_replace('OFFSET 1', 'OFFSET 4', $plain);
        $last = $get->execute($this->context, ['report_mode' => 'query', 'query' => $pastEnd])->getOutput();
        self::assertSame([], $last['items']);
        self::assertSame(4, $last['total']);
        self::assertFalse($last['has_more']);
        $none = str_replace('>= 9.00', '> 50', $query) . '0';
        $empty = $get->execute($this->context, ['report_mode' => 'query', 'query' => $none])->getOutput();
        self::assertSame([], $empty['items']);
        self::assertSame(0, $empty['total']);
        self::assertFalse($empty['has_more']);
    }

    public function testFilteringOutEveryGroupCannotHideMissingRates(): void
    {
        $this->order('bad', 30, 'bank', ['base_currency_code' => $this->foreign(), 'base_to_global_rate' => 0]);
        $result = $this->om()->get(ActionPool::class)->get('data.sales_report')->execute($this->context, [
            'report_mode' => 'query',
            'query' => 'FROM sales SHOW orders GROUP BY day HAVING orders > 5 '
                . 'SINCE 2024-03-30 UNTIL 2024-04-01 LIMIT 1 OFFSET 3',
        ]);
        self::assertTrue($result->isFailure());
        self::assertStringContainsString('exchange rate', (string) $result->getError());
    }

    public function testProjectedPaymentRowsKeepTheStableOrderAndOnlyReturnSelectedMeasures(): void
    {
        $this->order('one', 10, 'card', ['base_total_paid' => 8, 'base_total_refunded' => 2]);
        $this->order('two', 30, 'bank', ['base_total_paid' => 30, 'base_total_refunded' => 25]);
        $get = $this->om()->get(ActionPool::class)->get('data.sales_report');
        $config = ['report_mode' => 'query', 'query' => 'FROM payments SHOW net_payments, refunds '
            . 'GROUP BY payment_method SINCE 2024-03-30 UNTIL 2024-04-01 ORDER BY net_payments DESC LIMIT 1'];
        $report = $get->execute($this->context, $config)->getOutput();
        self::assertSame(2, $report['total']);
        self::assertTrue($report['has_more']);
        self::assertSame([['payment_method' => 'card', 'label' => 'card', 'net_payments' => '6.00', 'refunds' => '2.00']],
            $report['items']);
        $config['query'] = 'FROM inventory SHOW products';
        self::assertArrayHasKey('query', $get->findConfigProblems($config));
        self::assertTrue($get->execute($this->context, $config)->isFailure());
        self::assertSame([], $get->getConfiguredRecordFields($config));
        $config['query'] = 'FROM sales SHOW orders WHERE status = \'processing\' SINCE 2024-03-30 UNTIL 2024-04-01';
        $config['conditions'] = 'not a filter';
        self::assertTrue($get->simulate($this->context, $config)->isFailure());
    }

    public function testTimeSeriesKeepsLateOrdersAndReturnsAtMostTheRequestedDates(): void
    {
        $this->order('year', 24, 'card', ['created_at' => $this->utc('2024-12-31 16:00:00')]);
        $get = $this->om()->get(ActionPool::class)->get('data.sales_report');
        $output = $get->execute($this->context, ['report_mode' => 'query',
            'query' => 'FROM sales SHOW orders, total_sales TIMESERIES day SINCE 2024-01-01 UNTIL 2024-12-31 '
                . 'ORDER BY day DESC LIMIT 2'])->getOutput();
        self::assertSame(366, $output['total']);
        self::assertTrue($output['has_more']);
        self::assertSame(['2024-12-31', '2024-12-30'], array_column($output['items'], 'day'));
        self::assertSame(['24.00', '0.00'], array_column($output['items'], 'total_sales'));
    }

    public function testAProductQueryCountsDistinctOrdersBeforeLimitingTheRows(): void
    {
        $id = $this->order('items', 75, 'card');
        $this->product($id, 'A', 1, 25);
        $this->product($id, 'B', 2, 50);
        $get = $this->om()->get(ActionPool::class)->get('data.product_report');
        $config = ['report_mode' => 'query', 'query' => 'FROM products SHOW quantity_ordered, orders '
            . 'SINCE 2024-03-30 UNTIL 2024-04-01'];
        $report = $get->execute($this->context, $config)->getOutput();
        self::assertSame(1, $report['items'][0]['orders']);
        self::assertSame(3.0, (float) $report['items'][0]['quantity_ordered']);
    }

    public function testPaymentMeasuresAreScopedFilteredRankedAndConvertedBeforeTheLimit(): void
    {
        $this->order('first', 10, 'card', ['base_total_paid' => 8, 'base_total_refunded' => 2]);
        $this->order('second', 20, 'card', ['base_currency_code' => $this->foreign(), 'base_to_global_rate' => 2]);
        $this->order('third', 50, 'bank');
        $this->order('hidden', 120, 'wire', ['store_id' => 0]);
        $this->order('void', 210, 'wire', ['state' => 'canceled']);
        $this->order('outside', 120, 'wire', ['created_at' => $this->utc('2024-04-02 00:00:00')]);
        $get = $this->om()->get(ActionPool::class)->get('data.sales_report');
        $config = ['group_by' => 'payment_method', 'sort' => 'revenue', 'limit' => '1'] + self::RANGE;
        $output = $get->simulate($this->context, $config)->getOutput();
        self::assertSame(1, $output['count']);
        self::assertSame(2, $output['total']);
        self::assertTrue($output['has_more']);
        self::assertSame('bank', $output['items'][0]['key']);
        self::assertSame('50.00', $output['items'][0]['revenue']);
        $card = $get->simulate($this->context, [
            'conditions' => '{"conditions":[{"attribute":"payment_method","operator":"==","value":"card"}]}',
        ] + $config)->getOutput();
        self::assertSame(1, $card['total']);
        self::assertFalse($card['has_more']);
        $row = $card['items'][0];
        self::assertSame('card', $row['key']);
        self::assertSame(2, $row['orders']);
        self::assertSame('50.00', $row['revenue']);
        self::assertSame('25.00', $row['average']);
        self::assertSame('8.00', $row['paid']);
        self::assertSame('2.00', $row['refunded']);
        self::assertSame('48.00', $row['after_refunds']);
        self::assertSame('6.00', $row['net_paid']);
        self::assertSame($this->currency, $row['currency']);
        self::assertArrayNotHasKey('customer_email', $row);

        // A bad rate in a row below the cutoff could change the winner.
        $this->order('bad', 1, 'other', ['base_currency_code' => $this->foreign(), 'base_to_global_rate' => 0]);
        $invalid = $get->simulate($this->context, $config);
        self::assertTrue($invalid->isFailure());
        self::assertStringContainsString($this->currency, (string) $invalid->getError());
    }

    public function testGroupingUsesLocalMidnightAndEmptyReportsHaveNoInventedRow(): void
    {
        $get = $this->om()->get(ActionPool::class)->get('data.sales_report');
        $config = ['group_by' => 'day', 'sort' => 'key', 'direction' => 'asc'] + self::RANGE;
        $empty = $get->simulate($this->context, $config)->getOutput();
        self::assertSame([], $empty['items']);
        self::assertSame(0, $empty['total']);
        foreach (['2024-03-29 23:59:59', '2024-03-30 00:00:00', '2024-03-31 23:59:59',
            '2024-04-01 00:00:00', '2024-04-01 23:59:59'] as $index => $day) {
            $this->order('day' . $index, 10, 'card', ['created_at' => $this->utc($day)]);
        }
        $rows = $get->simulate($this->context, $config)->getOutput()['items'];
        self::assertSame(['2024-03-30', '2024-03-31', '2024-04-01'], array_column($rows, 'key'));
        self::assertSame([1, 1, 2], array_column($rows, 'orders'));
        foreach ([
            'week' => ['2024-03-25', '2024-04-01'],
            'quarter' => ['2024-Q1', '2024-Q2'],
            'year' => ['2024'],
        ] as $group => $keys) {
            $query = "FROM sales SHOW orders TIMESERIES $group SINCE 2024-03-30 UNTIL 2024-04-01";
            $result = $get->execute($this->context, ['report_mode' => 'query', 'query' => $query]);
            self::assertFalse($result->isFailure(), (string) $result->getError());
            $rows = $result->getOutput()['items'];
            self::assertSame($keys, array_column($rows, $group));
            self::assertSame($group === 'year' ? [4] : [2, 2], array_column($rows, 'orders'));
        }
    }

    public function testVisibleOrderLinesGiveAccurateQuantitiesAndFeedTheNextLoop(): void
    {
        $one = $this->order('line-a', 30, 'card');
        $two = $this->order('line-b', 20, 'card');
        $this->db()->insert($this->table('sales_order_payment'), ['method' => 'card', 'parent_id' => $one]);
        $parent = $this->product($one, 'bag', 2, 20);
        $this->product($one, 'child', 2, 20, $parent);
        $this->product($one, 'bag', 1.5, 15);
        $this->product($two, 'bag', 1, 10);
        $this->product($two, 'hat', 3, 10);
        $this->product($this->order('out', 200, 'card', ['store_id' => 0]), 'hidden', 100, 200);
        $get = $this->om()->get(ActionPool::class)->get('data.product_report');
        $config = ['group_by' => 'sku', 'sort' => 'quantity', 'limit' => '3',
            'conditions' => '{"conditions":[{"attribute":"payment_method","operator":"==","value":"card"}]}',
        ] + self::RANGE;
        $output = $get->simulate($this->context, $config)->getOutput();
        self::assertSame(['bag', 'hat'], array_column($output['items'], 'key'));
        self::assertSame(['4.5', '3'], array_column($output['items'], 'quantity'));
        self::assertSame([2, 1], array_column($output['items'], 'orders'));
        self::assertSame(['45.00', '10.00'], array_column($output['items'], 'subtotal'));

        $graph = ['schema' => 5, 'entry' => 'report', 'steps' => [
            'report' => ['type' => 'action', 'action' => 'data.product_report', 'config' => $config, 'next' => 'rows'],
            'rows' => ['type' => 'foreach', 'list' => 'steps.report.items', 'body' => 'note', 'next' => null],
            'note' => ['type' => 'action', 'action' => 'flow.log',
                'config' => ['message' => '{{ item.key }} {{ item.orders }}'], 'next' => null],
        ]];
        $variables = $this->om()->get(VariableCatalog::class)->getStepVariables(
            Definition::fromArray($graph),
            'note',
            [],
            []
        );
        self::assertContains('item.subtotal', array_column($variables, 'path'));
        $workflow = $this->createWorkflow(['definition' => $graph, 'websiteIds' => [$this->website]]);
        $execution = $this->seedExecution((int) $workflow->getWorkflowId(), $workflow->getDefinition(), $one, $this->store);
        $id = (int) $execution->getExecutionId();
        $this->om()->get(Executor::class)->execute($id);
        $messages = [];
        foreach ($this->stepRows($id) as $row) {
            if ($row['step_key'] === 'note') {
                $messages[] = json_decode($row['result'], true)['output']['message'];
            }
        }
        self::assertSame(['bag 2', 'hat 1'], $messages);
    }

    public function testEveryDimensionWorksWithMultiplePaymentRowsAndNoShippingAddress(): void
    {
        $id = $this->order('grouped', 99, 'first');
        $this->db()->insert($this->table('sales_order_payment'), ['parent_id' => $id, 'method' => 'second']);
        $this->product($id, 'cap', 1, 99);
        foreach (['data.sales_report', 'data.product_report'] as $code) {
            $action = $this->om()->get(ActionPool::class)->get($code);
            $form = array_column($action->getConfigForm(), null, 'name');
            foreach (array_column($form['group_by']['options'], 'value') as $group) {
                $result = $action->simulate($this->context, ['group_by' => $group] + self::RANGE);
                self::assertFalse($result->isFailure(), (string) $result->getError());
                $output = $result->getOutput();
                self::assertSame(1, $output['total'], $group);
                self::assertSame(1, $output['items'][0]['orders'], $group);
            }
        }
    }

    public function testOrdersOfADeletedStoreViewDoNotLookLikeAdminOrders(): void
    {
        $this->order('deleted', 40, 'card', ['store_id' => null]);
        $this->context = new ExecutionContext($this->om()->create(WorkflowExecution::class), simulation: true);
        $this->context->setPreviewWebsites([]);
        $rows = $this->om()->get(ActionPool::class)->get('data.sales_report')
            ->execute($this->context, ['group_by' => 'store'] + self::RANGE)->getOutput()['items'];
        self::assertSame(['Deleted store views'], array_column($rows, 'label'));
        self::assertSame(['40.00'], array_column($rows, 'revenue'));
    }

    public function testRankingLimitsTheQueryNotTheInputAndBreaksTiesByKey(): void
    {
        $id = $this->order('many', 600, 'card');
        foreach (range(100, 0) as $index) {
            $this->product($id, sprintf('item-%03d', $index), $index === 100 ? 10 : 1, 5);
        }
        $get = $this->om()->get(ActionPool::class)->get('data.product_report');
        $profiler = $this->db()->getProfiler();
        $enabled = $profiler->getEnabled();
        $profiler->clear()->setEnabled(true);
        try {
            $output = $get->execute($this->context, ['limit' => '100'] + self::RANGE)->getOutput();
        } finally {
            $profiler->setEnabled($enabled);
        }
        self::assertSame(101, $output['total']);
        self::assertCount(100, $output['items']);
        self::assertTrue($output['has_more']);
        self::assertSame('item-100', $output['items'][0]['key']);
        self::assertSame('item-000', $output['items'][1]['key']);
        self::assertSame('item-098', $output['items'][99]['key']);
        $queries = array_filter(
            $profiler->getQueryProfiles(\Zend_Db_Profiler::SELECT) ?: [],
            static fn (\Zend_Db_Profiler_Query $query): bool => str_contains($query->getQuery(), 'sales_order_item')
        );
        self::assertCount(1, $queries);
        self::assertStringContainsString('LIMIT 100', reset($queries)->getQuery());
    }

    public function testMalformedChoicesAndUnresolvedDatesCannotBroadenAReport(): void
    {
        $this->order('invalid', 80, 'card');
        foreach (['data.sales_report', 'data.product_report'] as $code) {
            $action = $this->om()->get(ActionPool::class)->get($code);
            foreach ([
                ['limit' => '101'], ['limit' => -5], ['group_by' => 'unknown'], ['sort' => 'missing'],
                ['conditions' => '{'], ['conditions' => ['x']], ['from' => '{{ trigger.day }}'],
                ['to' => '2024-04-31'], ['direction' => 'other'], ['to' => '2026-01-01'],
            ] as $invalid) {
                $result = $action->simulate($this->context, $invalid + self::RANGE);
                self::assertTrue($result->isFailure(), (string) json_encode($invalid));
                self::assertArrayNotHasKey('items', $result->getOutput());
            }
        }
    }

    private function product(int $id, string $sku, float $qty, int $subtotal, ?int $parent = null): int
    {
        $this->db()->insert($this->table('sales_order_item'), [
            'order_id' => $id, 'sku' => $sku, 'qty_ordered' => $qty, 'base_row_total' => $subtotal,
            'parent_item_id' => $parent, 'product_type' => 'simple',
        ]);
        return (int) $this->db()->lastInsertId();
    }

    private function order(string $number, int $value, string $method, array $fields = []): int
    {
        $this->db()->insert($this->table('sales_order'), $fields + [
            'store_id' => $this->store, 'increment_id' => 'WF-Report-' . $number,
            'created_at' => $this->utc('2024-03-31 12:00:00'), 'status' => 'wf_report', 'state' => 'processing',
            'base_grand_total' => $value, 'base_currency_code' => $this->currency, 'global_currency_code' => $this->currency,
            'base_to_global_rate' => 1, 'total_qty_ordered' => 2,
        ]);
        $order = (int) $this->db()->lastInsertId();
        $this->db()->insert($this->table('sales_order_payment'), ['method' => $method, 'parent_id' => $order]);
        return $order;
    }

    private function foreign(): string
    {
        return $this->currency === 'EUR' ? 'USD' : 'EUR';
    }

    private function utc(string $date): string
    {
        return (new \DateTimeImmutable($date, $this->zone))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}

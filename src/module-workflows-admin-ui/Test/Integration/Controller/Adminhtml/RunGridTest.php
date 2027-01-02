<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Test\Integration\Controller\Adminhtml;

use Magento\Framework\Acl\Builder;
use Magento\Framework\Message\MessageInterface;
use Magento\TestFramework\Bootstrap;
use Magento\TestFramework\TestCase\AbstractBackendController;
use MageOS\Workflows\Model\Execution\RunSummary;
use MageOS\Workflows\Model\Lookup\EntityLookupPool;
use MageOS\Workflows\Model\Lookup\RecordAccess;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;
use MageOS\WorkflowsAdminUi\Model\ResourceModel\WorkflowExecution\Grid\Collection;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * What the list of runs shows for an address, and what it says about each run
 *
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class RunGridTest extends AbstractBackendController
{
    use WorkflowEngineTestTrait;

    /**
     * @var string
     */
    protected $uri = 'backend/mageos_workflows/execution/index';

    /**
     * @var string
     */
    protected $resource = 'MageOS_Workflows::view';

    /** @var array<string, int> */
    private array $runs = [];

    /**
     * @param array<string, string|string[]> $filters
     * @param string[] $expected names of the runs, see seedRuns()
     */
    #[DataProvider('filters')]
    public function testShowsTheRunsOfAFilterAndSaysWhatIsLeftOut(
        array $filters,
        array $expected,
        int $skippedHidden = 0
    ): void {
        $this->seedRuns();

        self::assertSame([$expected, $skippedHidden], $this->load($filters));
    }

    /**
     * @return array<string, array{0: array<string, string|string[]>, 1: string[], 2?: int}>
     */
    public static function filters(): array
    {
        $all = ['done', 'failed', 'retrying', 'decision', 'time', 'canceled', 'old'];

        return [
            'nothing' => [[], $all, 1],
            'skipped ones, too' => [['skipped' => 'shown'], [...$all, 'skipped']],
            'only skipped ones' => [['status' => ['skipped']], ['skipped']],
            'failed' => [['status' => ['failed']], ['failed', 'old']],
            'failed today' => [['status' => ['failed'], 'period' => 'today'], ['failed']],
            'failed in the last 7 days' => [['status' => ['failed'], 'period' => 'week'], ['failed']],
            'being tried again' => [['status' => ['retrying']], ['retrying']],
            'needs a decision' => [['status' => ['decision']], ['decision']],
            'waiting' => [['status' => ['waiting']], ['time']],
            'everything that waits' => [
                ['status' => ['waiting', 'retrying', 'decision']],
                ['retrying', 'decision', 'time'],
            ],
            'problems' => [['status' => ['failed', 'retrying']], ['failed', 'retrying', 'old']],
        ];
    }

    public function testTheAddressSaysWhatIsFiltered(): void
    {
        $this->getRequest()->setQueryValue(['filters' => ['status' => ['failed'], 'workflow_id' => '${ 7 * 7 }']]);
        $this->dispatch($this->uri);
        $body = (string) $this->getResponse()->getBody();

        self::assertStringContainsString('"applied":{"status":["failed"],"placeholder":true}', $body);
        self::assertStringNotContainsString('${ 7 * 7 }', $body);
    }

    public function testSaysInOneLineWhatHappened(): void
    {
        $this->seedRuns();
        $summaries = $this->_objectManager->get(RunSummary::class)->get(array_values($this->runs));
        $texts = array_map(static fn (int $id): string => $summaries[$id]['text'], $this->runs);

        self::assertSame('Tell the warehouse', $texts['done']);
        self::assertSame('Tell the warehouse: No connection', $texts['failed']);
        self::assertStringStartsWith('Tell the warehouse: No connection. Next attempt: ', $texts['retrying']);
        self::assertStringStartsWith('Waits for a decision until ', $texts['decision']);
        self::assertStringStartsWith('Goes on ', $texts['time']);
        self::assertSame('Didn\'t match: Grand total is at least 100 (it was 20)', $texts['skipped']);
        self::assertSame([
            'done' => 'done', 'failed' => 'problem', 'retrying' => 'problem', 'decision' => 'waiting',
            'time' => 'waiting', 'canceled' => 'canceled', 'old' => 'problem', 'skipped' => 'nothing',
        ], array_map(static fn (int $id): string => $summaries[$id]['level'], $this->runs));
    }

    public function testFindsTheRunsThatSentAnEmailToAnAddress(): void
    {
        $this->seedRuns();
        $this->seedEmails();

        self::assertSame([['done'], 0], $this->load([], 'the_boss@example.com'));
        foreach (['%The\_Boss%' => 1, '%the%' => 2, '%example.com%' => 0, '%%' => 0] as $like => $count) {
            $runs = $this->_objectManager->create(Collection::class);
            $runs->addFieldToFilter('email_to', ['like' => $like]);
            self::assertSame($count, $runs->getSize(), $like);
        }
    }

    public function testSaysNothingAboutAddressesToThoseWhoMayNotSeeThem(): void
    {
        $this->seedRuns();
        $this->seedEmails();
        $this->_objectManager->get(Builder::class)->getAcl()
            ->deny(Bootstrap::ADMIN_ROLE_ID, 'Magento_Sales::actions_view');
        foreach (['email_to', 'fulltext'] as $field) {
            $runs = $this->_objectManager->create(Collection::class);
            $runs->addFieldToFilter($field, ['like' => '%the\_boss@example.com%']);
            self::assertSame(0, $runs->getSize(), $field);
        }
    }

    /**
     * @param string[] $selected
     * @param string[] $success
     * @param string[] $notice
     */
    #[DataProvider('cancellations')]
    public function testSaysWhatCouldNotBeCanceled(array $selected, array $success, array $notice): void
    {
        $this->seedRuns();
        $this->getRequest()->setMethod('POST')->setParams([
            'namespace' => 'mageos_workflow_executions_listing',
            'selected' => array_values(array_intersect_key($this->runs, array_flip($selected))),
        ]);
        $this->dispatch('backend/mageos_workflows/execution/massCancel');

        $this->assertSessionMessages(self::equalTo($success), MessageInterface::TYPE_SUCCESS);
        $this->assertSessionMessages(self::equalTo($notice), MessageInterface::TYPE_NOTICE);
    }

    /**
     * @return array<string, array{string[], string[], string[]}>
     */
    public static function cancellations(): array
    {
        return [
            'an old one' => [['done'], [], ['This run has already ended, so there was nothing to cancel.']],
            'mixed' => [['time', 'retrying', 'failed'], ['2 runs canceled.'], ['1 run had already ended.']],
            'open ones' => [['time'], ['1 run canceled.'], []],
        ];
    }

    public function testLooksForTheRecordOnce(): void
    {
        $this->seedRuns();
        $pool = new class ($this->_objectManager->get(RecordAccess::class)) extends EntityLookupPool {
            /** @var string[] */
            public array $queries = [];

            public function findIds(string $query): array
            {
                $this->queries[] = $query;

                return ['sales_order' => [1]];
            }
        };
        $this->_objectManager->addSharedInstance($pool, EntityLookupPool::class);

        self::assertCount(7, $this->load([], '000000001')[0]);
        self::assertSame(['000000001'], $pool->queries);
    }

    #[DataProvider('manyRuns')]
    public function testCountsTheRunsOfATypeOrStoreWithoutReadingThem(string $field, string $value): void
    {
        $this->seedRuns();
        $collection = $this->_objectManager->create(Collection::class);
        $collection->addFieldToFilter($field, ['eq' => $value]);

        self::assertSame(8, $collection->getSize());
        $plan = $this->db()->fetchRow('EXPLAIN ' . $collection->getSelectCountSql());
        self::assertStringNotContainsString('ENTITY_TYPE_ENTITY_ID', (string) $plan['possible_keys']);
        self::assertStringNotContainsString('STORE_ID', (string) $plan['possible_keys']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function manyRuns(): array
    {
        return ['type' => ['entity_type', 'sales_order'], 'store view' => ['store_id', '1']];
    }

    public function testReadsNoLaterRunsToShowThoseUntilADay(): void
    {
        $this->seedRuns();
        $filters = ['triggered_at' => ['to' => gmdate('m/d/Y', time() - 3 * 86400)]];
        $collection = $this->_objectManager->create(Collection::class);
        $collection->addFieldToFilter('triggered_at', ['lteq' => $this->gmPast(3 * 86400)]);

        self::assertSame([['old'], 0], $this->load($filters));
        self::assertStringContainsString(
            'main_table.execution_id <= ' . $this->runs['old'] . ' AND',
            (string) $collection->getSelect()
        );
    }

    public function testFindsTheRunsOfAnEventByItsWholeId(): void
    {
        $this->seedRuns();
        $eventId = 'c0a1b2c3-0000-4000-8000-000000000001';
        $this->db()->update(
            $this->table('mageos_workflow_execution'),
            ['origin_uuid' => $eventId],
            ['execution_id = ?' => $this->runs['done']]
        );

        self::assertSame([['done'], 0], $this->load(['origin_uuid' => ' ' . $eventId]));
        $collection = $this->_objectManager->create(Collection::class);
        $collection->addFieldToFilter('origin_uuid', ['like' => '%c0a1b2c3%']);
        self::assertSame(0, $collection->getSize(), 'A part would mean to read every run');
    }

    /**
     * @param array<string, string|array<int|string, string>> $filters
     * @return array{string[], int} names of the runs shown, number of skipped runs left out
     */
    private function load(array $filters, string $search = ''): array
    {
        $this->resetRequest();
        $this->getRequest()->setQueryValue([
            'namespace' => 'mageos_workflow_executions_listing',
            'search' => $search,
            'filters' => ['placeholder' => 'true'] + $filters,
            'paging' => ['pageSize' => 50, 'current' => 1],
            'sorting' => ['field' => 'execution_id', 'direction' => 'asc'],
        ]);
        $this->getRequest()->getHeaders()->addHeaderLine('X-Requested-With', 'XMLHttpRequest');
        $this->getRequest()->getHeaders()->addHeaderLine('Accept', 'application/json');
        $this->dispatch('backend/mui/index/render');
        $data = json_decode((string) $this->getResponse()->getBody(), true, 512, JSON_THROW_ON_ERROR);
        $names = array_flip($this->runs);

        self::assertSame(count($data['items']), (int) $data['totalRecords']);

        return [
            array_map(static fn (array $row): string => $names[(int) $row['execution_id']], $data['items']),
            (int) $data['skippedHidden'],
        ];
    }

    private function seedEmails(): void
    {
        foreach (['done' => 'the_boss@example.com', 'time' => 'theXboss@example.com'] as $run => $recipient) {
            $this->db()->insert($this->table('mageos_workflow_email'), [
                'execution_id' => $this->runs[$run],
                'step_key' => 'tell',
                'recipient' => $recipient,
                'subject' => 'Hello',
            ]);
        }
    }

    private function seedRuns(): void
    {
        $this->db()->delete($this->table('mageos_workflow_execution'));
        $workflow = $this->createWorkflow(['definition' => [
            'schema' => 1,
            'entry' => 'tell',
            'steps' => ['tell' => [
                'type' => 'action', 'action' => 'order.add_comment', 'config' => ['comment' => 'x'],
                'next' => null,
            ]],
            'ui' => ['nodes' => ['tell' => ['title' => 'Tell the warehouse']]],
        ]]);
        foreach ([
            'done' => ['status' => 'complete'],
            'failed' => ['status' => 'failed'],
            'retrying' => ['status' => 'waiting', 'waiting_for' => 'retry'],
            'decision' => ['status' => 'waiting', 'waiting_for' => 'approval'],
            'time' => ['status' => 'waiting', 'waiting_for' => 'time'],
            'canceled' => ['status' => 'cancelled'],
            'old' => ['status' => 'failed', 'triggered_at' => $this->gmPast(8 * 86400)],
            'skipped' => ['status' => 'skipped', 'condition_checks' => json_encode([
                ['label' => 'Status', 'operator' => 'is', 'expected' => 'New', 'actual' => 'New', 'matched' => true],
                ['label' => 'Country', 'operator' => 'is', 'expected' => 'Germany', 'actual' => 'Austria',
                    'matched' => false, 'group_matched' => true],
                ['label' => 'Grand total', 'operator' => 'is at least', 'expected' => '100', 'actual' => '20',
                    'matched' => false],
                ['label' => 'Customer group', 'operator' => 'is', 'expected' => 'VIP', 'actual' => null,
                    'matched' => false, 'checked' => false],
            ])],
        ] as $name => $values) {
            $executionId = (int) $this->seedExecution(
                (int) $workflow->getWorkflowId(),
                $workflow->getDefinition(),
                1,
                1
            )->getExecutionId();
            $this->db()->update(
                $this->table('mageos_workflow_execution'),
                $values + ['triggered_at' => $this->gmPast(0)],
                ['execution_id = ?' => $executionId]
            );
            $this->runs[$name] = $executionId;
            if ($values['status'] === 'cancelled' || $values['status'] === 'skipped') {
                continue;
            }
            $this->db()->insert($this->table('mageos_workflow_execution_step'), [
                'execution_id' => $executionId,
                'step_key' => 'tell',
                'status' => $values['status'],
                'error' => in_array($name, ['failed', 'retrying'], true) ? 'No connection' : null,
                'resume_at' => $values['status'] === 'waiting' ? gmdate('Y-m-d H:i:s', time() + 3600) : null,
            ]);
        }
    }
}

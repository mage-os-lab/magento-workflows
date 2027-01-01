<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Test\Integration\Model\Segment;

use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\Engine\Dispatcher;
use MageOS\Workflows\Model\Suppression\WorkflowSuppression;
use MageOS\WorkflowsCustomer\Model\Segment\DeliverChanges;
use MageOS\WorkflowsCustomer\Model\Segment\Membership;
use MageOS\WorkflowsCustomer\Model\Segment\Monitor;
use MageOS\WorkflowsCustomer\Model\Segment\Segment;
use MageOS\WorkflowsCustomer\Model\Segment\SegmentCatalog;
use MageOS\WorkflowsCustomer\Model\Segment\SegmentStart;
use MageOS\WorkflowsTriggersCore\Test\Integration\RunsWorkflows;
use PHPUnit\Framework\TestCase;

/**
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class SegmentMonitorTest extends TestCase
{
    use RunsWorkflows;

    private \DateTimeImmutable $now;
    private Monitor $monitor;
    private Segment $segment;
    private WorkflowRepositoryInterface $repository;

    protected function setUp(): void
    {
        $this->holdQueue();
        $this->now = new \DateTimeImmutable('2026-03-08T15:00:00Z');
        $this->monitor = $this->om()->get(Monitor::class);
        $this->repository = $this->om()->get(WorkflowRepositoryInterface::class);
        $this->segment = $this->segment('Buyers', 'orders', 'gte', 1);
    }

    public function testChangesStartOnlyTheRightWorkflowAndAllowReentry(): void
    {
        $first = $this->customer('first');
        $second = $this->customer('second');
        $order = $this->order($first);
        $join = $this->watch(SegmentStart::JOINED);
        $leave = $this->watch(SegmentStart::LEFT);
        $this->tick(0);
        self::assertSame([], $this->runs($join));
        self::assertSame([], $this->runs($leave));
        self::assertSame(1, $this->members($join));
        $this->order($second);
        $this->state($order, 'canceled');
        $this->tick(4);
        self::assertSame([], $this->runs($join));
        $this->monitor->runAt($this->now->modify('+5 minutes'));
        // The job contains identifiers. The consumer loads the customer only when the workflow runs.
        $queued = $this->onlyRun($join);
        self::assertArrayNotHasKey('email', $queued['trigger']);
        self::assertSame($second, $queued['trigger']['customer_id']);
        $this->work();
        $this->tick(10);
        $arrival = $this->onlyRun($join);
        $departure = $this->onlyRun($leave);
        self::assertSame('complete', $arrival['status'], $arrival['error']);
        self::assertSame('complete', $departure['status'], $departure['error']);
        self::assertSame($second, $arrival['entity']);
        self::assertSame($first, $departure['entity']);
        self::assertSame(1, $arrival['trigger']['store_id']);
        self::assertSame($second, $arrival['trigger']['customer_id']);
        self::assertArrayNotHasKey('segment', $arrival['trigger']);
        $this->state($order, 'processing');
        $this->tick(15);
        $this->state($order, 'canceled');
        $this->tick(20);
        $this->state($order, 'processing');
        $this->tick(25);
        self::assertSame([$second, $first, $first], array_column($this->runs($join), 'entity'));
        self::assertSame([$first, $first], array_column($this->runs($leave), 'entity'));
    }

    /**
     * @magentoDataFixture Magento/Store/_files/second_store.php
     */
    public function testRunsUseTheStoreViewOfTheAccountIfItIsOnTheWebsite(): void
    {
        $stores = $this->om()->get(StoreManagerInterface::class);
        $second = (int) $stores->getStore('fixture_second_store')->getId();
        $own = $this->customer('own');
        $none = $this->customer('none');
        $this->db()->update($this->table('customer_entity'), ['store_id' => $second], ['entity_id = ?' => $own]);
        $this->db()->update($this->table('customer_entity'), ['store_id' => 0], ['entity_id = ?' => $none]);
        $workflow = $this->watch(SegmentStart::JOINED);
        $this->tick(0);
        $this->order($own);
        $this->order($none);
        $this->tick(5);
        $used = [];
        foreach ($this->runs($workflow) as $run) {
            $used[$run['entity']] = $run['trigger']['store_id'];
        }
        self::assertCount(2, $used);
        self::assertSame($second, $used[$own]);
        self::assertSame((int) $stores->getWebsite(1)->getDefaultStore()->getId(), $used[$none]);
    }

    public function testTheNextCronTickMayStartAFewSecondsEarlierInTheMinute(): void
    {
        $id = $this->customer('jitter');
        $workflow = $this->watch(SegmentStart::JOINED);
        $this->monitor->runAt($this->now->modify('+4 seconds'));
        $this->order($id);
        $this->monitor->runAt($this->now->modify('+4 minutes 59 seconds'));
        self::assertSame([], $this->runs($workflow));
        $this->monitor->runAt($this->now->modify('+5 minutes 3 seconds'));
        $this->work();
        self::assertSame($id, $this->onlyRun($workflow)['entity']);
    }

    public function testRollingDatesWorkWithoutAnotherCustomerSave(): void
    {
        $id = $this->customer('recent');
        $recent = $this->segment('Recent', 'registered', 'within', 7);
        $old = $this->segment('Older', 'registered', 'before', 7);
        $left = $this->watch(SegmentStart::LEFT, $recent);
        $joined = $this->watch(SegmentStart::JOINED, $old);
        $this->tick(0);
        $this->tick(6 * 1440);
        self::assertSame([], $this->runs($left));
        self::assertSame([], $this->runs($joined));
        $this->tick(7 * 1440);
        self::assertSame($id, $this->onlyRun($left)['entity']);
        self::assertSame($id, $this->onlyRun($joined)['entity']);
    }

    public function testActivationHasItsOwnBaselineAndDisablingClearsIt(): void
    {
        $buyer = $this->customer('buyer');
        $original = $this->watch(SegmentStart::JOINED);
        $this->tick(0);
        $this->order($buyer);
        $new = $this->watch(SegmentStart::JOINED);
        $model = $this->repository->getById($original);
        $model->setName('A better name');
        $this->repository->save($model);
        WorkflowSuppression::scope(fn () => $this->tick(5));
        self::assertSame([], $this->runs($original));
        $this->tick(6);
        self::assertSame($buyer, $this->onlyRun($original)['entity']);
        self::assertSame([], $this->runs($new));
        $before = $this->subscription($new);
        self::assertSame(1, $this->members($new));
        $model = $this->repository->getById($new);
        $model->setStatus(WorkflowInterface::STATUS_DISABLED);
        $this->repository->save($model);
        self::assertSame([], $this->subscription($new));
        self::assertSame(0, $this->countForWatch((int) $before['watch_id']));
        $model->setStatus(WorkflowInterface::STATUS_ENABLED);
        $this->repository->save($model);
        $this->tick(11);
        self::assertSame([], $this->runs($new));
        self::assertSame(1, $this->members($new));
    }

    public function testAccountDeletionRemovesMembershipWithoutStartingALeaveWorkflow(): void
    {
        $id = $this->customer('gone');
        $this->order($id);
        $workflow = $this->watch(SegmentStart::LEFT);
        $this->tick(0);
        self::assertSame(1, $this->members($workflow));
        $this->db()->delete($this->table('customer_entity'), ['entity_id = ?' => $id]);
        self::assertSame(0, $this->members($workflow));
        $this->tick(5);
        self::assertSame([], $this->runs($workflow));
    }

    /**
     * @magentoConfigFixture default/customer/account_share/scope 1
     */
    public function testMovingAnAccountBetweenWebsitesDoesNotDiscloseItToThePreviousWebsite(): void
    {
        $id = $this->customer('moving');
        $this->order($id);
        $workflow = $this->watch(SegmentStart::LEFT);
        $this->tick(0);
        self::assertSame(1, $this->members($workflow));
        $this->db()->update($this->table('customer_entity'), ['website_id' => 0], ['entity_id = ?' => $id]);
        $this->tick(5);
        self::assertSame([], $this->runs($workflow));
        self::assertSame(0, $this->members($workflow));
    }

    public function testCrashAfterDispatchRetriesWithoutCreatingAnotherRun(): void
    {
        $id = $this->customer('retry');
        $workflow = $this->watch(SegmentStart::JOINED);
        $this->tick(0);
        $this->order($id);
        $watch = $this->subscription($workflow);
        $this->om()->get(Membership::class)->refresh(
            $this->segment,
            [(int) $watch['watch_id']],
            $this->now->modify('+5 minutes')
        );
        $real = $this->om()->get(Dispatcher::class);
        $sender = $this->createMock(Dispatcher::class);
        $sender->method('matchesScope')->willReturn(true);
        $sender->expects(self::once())->method('dispatchLoaded')->willReturnCallback(
            static function (WorkflowInterface $workflow, array $payload) use ($real): void {
                $real->dispatchLoaded($workflow, $payload);
                throw new \RuntimeException('Stopped before acknowledgement');
            }
        );
        try {
            $this->om()->create(DeliverChanges::class, ['dispatcher' => $sender])->deliver($this->segment, $watch);
            self::fail('Expected an interruption after dispatch.');
        } catch (\RuntimeException $error) {
            self::assertSame('Stopped before acknowledgement', $error->getMessage());
        }
        self::assertSame(1, $this->members($workflow, true));
        $this->tick(6);
        self::assertSame(0, $this->members($workflow, true));
        self::assertSame($id, $this->onlyRun($workflow)['entity']);
    }

    public function testBacklogDrainsBetweenScansWithoutRecheckingTheSegment(): void
    {
        $workflow = $this->watch(SegmentStart::JOINED);
        $this->tick(0);
        $watch = $this->subscription($workflow);
        $rows = [];
        for ($i = 0; $i <= DeliverChanges::BATCH_SIZE; ++$i) {
            $rows[] = ['watch_id' => $watch['watch_id'], 'customer_id' => $this->customer('batch' . $i), 'pending' => 1];
        }
        $this->db()->insertMultiple($this->table(Membership::MEMBER), $rows);
        $sender = $this->createMock(Dispatcher::class);
        $sender->method('matchesScope')->willReturn(true);
        $sender->expects(self::exactly(count($rows)))->method('dispatchLoaded')->willReturn(null);
        $delivery = $this->om()->create(DeliverChanges::class, ['dispatcher' => $sender]);
        $monitor = $this->om()->create(Monitor::class, ['delivery' => $delivery]);
        $monitor->runAt($this->now->modify('+1 minute'));
        self::assertSame(1, $this->members($workflow, true));
        $monitor->runAt($this->now->modify('+2 minutes'));
        self::assertSame(0, $this->members($workflow, true));
        self::assertSame($watch['checked_at'], $this->subscription($workflow)['checked_at']);
    }

    public function testCannotEnableWithoutAPersistedSegment(): void
    {
        $this->expectException(LocalizedException::class);
        $this->watch(SegmentStart::JOINED, $this->om()->get(SegmentCatalog::class)->prepare(1, 'all', [
            ['field' => 'orders', 'operator' => 'gte', 'value' => '2'],
        ]));
    }

    private function tick(int $minutes): void
    {
        $this->monitor->runAt($this->now->modify("+$minutes minutes"));
        $this->work();
    }

    private function segment(string $name, string $field, string $operator, int $value): Segment
    {
        $catalog = $this->om()->get(SegmentCatalog::class);
        $segment = $catalog->prepare(1, 'all', [compact('field', 'operator', 'value')], $name);
        $catalog->save($segment);
        return $segment;
    }

    private function watch(string $event, ?Segment $segment = null): int
    {
        return (int) $this->createWorkflow([
            'triggerRef' => $event, 'entityType' => 'customer', 'websiteIds' => [1],
            'definition' => [
                'schema' => 5, 'entry' => 'note',
                'trigger_config' => ['segment' => ($segment ?? $this->segment)->code],
                'steps' => ['note' => [
                    'type' => 'action', 'action' => 'flow.log',
                    'config' => ['message' => 'Customer changed segment'], 'next' => null,
                ]],
            ],
        ])->getWorkflowId();
    }

    private function customer(string $name): int
    {
        $table = $this->table('customer_entity');
        $this->db()->insert($table, [
            'website_id' => 1, 'store_id' => 1, 'email' => $name . '@segment.test',
            'created_at' => $this->now->format('Y-m-d H:i:s'), 'group_id' => 1,
        ]);
        return (int) $this->db()->lastInsertId($table);
    }

    private function order(int $id): int
    {
        $table = $this->table('sales_order');
        $this->db()->insert($table, [
            'store_id' => 1, 'customer_id' => $id, 'customer_is_guest' => 0, 'state' => 'processing',
        ]);
        return (int) $this->db()->lastInsertId($table);
    }

    private function state(int $id, string $state): void
    {
        $this->db()->update($this->table('sales_order'), ['state' => $state], ['entity_id = ?' => $id]);
    }

    /** @return array<string, mixed> */
    private function subscription(int $workflow): array
    {
        $db = $this->db();
        return (array) ($db->fetchRow($db->select()->from($this->table(Membership::WATCH))
            ->where('workflow_id = ?', $workflow)) ?: []);
    }

    private function members(int $workflow, bool $pending = false): int
    {
        return $this->countForWatch((int) $this->subscription($workflow)['watch_id'], $pending);
    }

    private function countForWatch(int $watch, bool $pending = false): int
    {
        $db = $this->db();
        $query = $db->select()->from($this->table(Membership::MEMBER), ['member_id'])->where('watch_id = ?', $watch);
        if ($pending) {
            $query->where('pending = 1');
        }
        return count($db->fetchCol($query));
    }
}

<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Test\Integration\Action\Data;

use Magento\Store\Model\StoreManagerInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Model\Search\RecordSearch;
use MageOS\Workflows\Model\WorkflowExecution;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;
use MageOS\WorkflowsCatalog\Action\Data\ProductVisits;
use MageOS\WorkflowsCatalog\Model\Report\ProductVisitsQuery;
use PHPUnit\Framework\TestCase;

/**
 * @magentoDbIsolation enabled
 */
class ProductVisitsTest extends TestCase
{
    use WorkflowEngineTestTrait;

    private const RANGE = ['period' => 'custom', 'from' => '2024-06-07', 'to' => '2024-06-08'];

    private ExecutionContext $context;
    private ProductVisits $report;
    private int $store;
    private \DateTimeZone $zone;

    protected function setUp(): void
    {
        $base = $this->om()->get(StoreManagerInterface::class)->getDefaultStoreView();
        $this->store = (int) $base->getId();
        $websites = [(int) $base->getWebsiteId()];
        $this->zone = $this->om()->get(RecordSearch::class)->getTimezone($websites);
        $this->context = new ExecutionContext($this->om()->create(WorkflowExecution::class), simulation: true);
        $this->context->setPreviewWebsites($websites);
        $this->report = $this->om()->get(ActionPool::class)->get('data.product_visits');
    }

    /**
     * @magentoConfigFixture default/reports/options/enabled 1
     * @magentoConfigFixture default/reports/options/product_view_enabled 1
     */
    public function testTheLookbackAndExactInactivityBoundaryWorkAcrossMidnight(): void
    {
        self::assertSame('Magento_Reports::viewed', $this->report->getAclResource());
        $this->view('06 23:58');
        $this->view('07 00:03');
        $this->view('07 00:32', ['object_id' => 999]);
        $this->view('07 01:02');
        $this->view('07 01:02');
        $this->view('07 23:45');
        $this->view('08 00:01');
        $this->view('08 00:01', ['subtype' => 0]);
        $this->view('09 00:00');
        $this->view('07 12:00', ['store_id' => 0]);
        $this->view('07 12:00', ['subject_id' => 0]);
        $this->view('07 12:00', ['event_type_id' => 4]);

        $result = $this->report->simulate($this->context, self::RANGE + ['sort' => 'key', 'direction' => 'asc']);
        self::assertFalse($result->isFailure(), (string) $result->getError());
        $rows = $result->getOutput()['items'];
        self::assertCount(2, $rows);
        self::assertSame([
            'key' => '2024-06-07', 'label' => '2024-06-07', 'visits' => 2, 'views' => 5,
            'visitors' => 1, 'viewed_products' => 2, 'guest_visits' => 2, 'customer_visits' => 0,
        ], $rows[0]);
        self::assertSame([
            'key' => '2024-06-08', 'label' => '2024-06-08', 'visits' => 1, 'views' => 2,
            'visitors' => 2, 'viewed_products' => 1, 'guest_visits' => 0, 'customer_visits' => 1,
        ], $rows[1]);
        self::assertStringNotContainsString('839234', json_encode($result->getOutput(), JSON_THROW_ON_ERROR));
        $byType = $this->report->execute($this->context, self::RANGE + ['group_by' => 'audience'])->getOutput();
        self::assertSame(['Guests', 'Signed-in customers'], array_column($byType['items'], 'label'));
        self::assertSame([6, 1], array_column($byType['items'], 'views'));
        $byStore = $this->report->execute($this->context, self::RANGE + ['group_by' => 'store'])->getOutput();
        self::assertSame((string) $this->store, $byStore['items'][0]['key']);
        self::assertSame(2, $byStore['items'][0]['visitors']);
        $month = $this->report->execute($this->context, self::RANGE + [
            'group_by' => 'month', 'audience' => 'customer',
        ])->getOutput()['items'];
        self::assertSame('2024-06', $month[0]['key']);
        self::assertSame(1, $month[0]['views']);
        $weekly = $this->report->execute($this->context, ['report_mode' => 'query',
            'query' => 'FROM product_visits SHOW views TIMESERIES week SINCE 2024-06-07 UNTIL 2024-06-17',
        ])->getOutput();
        self::assertSame(['2024-06-03', '2024-06-10', '2024-06-17'], array_column($weekly['items'], 'week'));
        // The wider range also includes Sunday, June 9. The view on June 6 is outside it.
        self::assertSame([8, 0, 0], array_column($weekly['items'], 'views'));
    }

    /**
     * @magentoConfigFixture default/reports/options/enabled 1
     * @magentoConfigFixture default/reports/options/product_view_enabled 1
     */
    public function testQueryKeepsTheAudienceFilterAndFillsDaysWithoutViews(): void
    {
        $this->view('07 00:01');
        $this->view('07 00:08');
        $this->view('08 09:00', ['subtype' => 0]);
        $query = [
            'report_mode' => 'query', 'audience' => 'guest',
            'query' => 'FROM product_visits SHOW visits, views TIMESERIES day SINCE 2024-06-07 UNTIL 2024-06-08',
        ];
        $result = $this->report->simulate($this->context, $query);
        self::assertFalse($result->isFailure(), (string) $result->getError());
        self::assertSame([
            ['day' => '2024-06-07', 'label' => '2024-06-07', 'visits' => 1, 'views' => 2],
            ['day' => '2024-06-08', 'label' => '2024-06-08', 'visits' => 0, 'views' => 0],
        ], $result->getOutput()['items']);
        $query['query'] = 'FROM product_visits SHOW visits, views SINCE 2024-06-07 UNTIL 2024-06-08';
        self::assertSame([['visits' => 1, 'views' => 2]], $this->report->execute($this->context, $query)
            ->getOutput()['items']);
        foreach (['FROM sessions SHOW visits', 'FROM product_visits SHOW subject_id',
                  'FROM product_visits SHOW visits GROUP BY visitor_id'] as $invalid) {
            $query['query'] = $invalid . ' SINCE today';
            self::assertTrue($this->report->execute($this->context, $query)->isFailure());
        }
    }

    /**
     * @magentoConfigFixture default/reports/options/enabled 1
     * @magentoConfigFixture default/reports/options/product_view_enabled 1
     */
    public function testEmptyPeriodsInvalidFiltersAndCostLimit(): void
    {
        $empty = $this->report->execute($this->context, self::RANGE);
        self::assertFalse($empty->isFailure(), (string) $empty->getError());
        self::assertSame([], $empty->getOutput()['items']);
        foreach ([['audience' => 'everyone'], ['group_by' => 'visitor_id'], ['sort' => 'subject_id'],
            ['conditions' => '{}'], ['from' => '{{ trigger.start }}']] as $invalid) {
            self::assertTrue($this->report->simulate($this->context, $invalid + self::RANGE)->isFailure());
        }
        $query = $this->om()->create(ProductVisitsQuery::class, ['maxViews' => 2]);
        $bounded = $this->om()->create(ProductVisits::class, ['query' => $query]);
        $this->view('06 23:36');
        $this->view('06 23:40');
        self::assertSame(0, $bounded->execute($this->context, self::RANGE)->getOutput()['total']);
        $this->view('06 23:45');
        $overflow = $bounded->execute($this->context, self::RANGE);
        self::assertTrue($overflow->isFailure());
        self::assertStringContainsString('shorter period', (string) $overflow->getError());
        $tooMany = $bounded->simulate($this->context, [
            'report_mode' => 'query', 'query' => 'FROM product_visits SHOW views SINCE 2024-06-07 UNTIL 2024-06-08',
        ]);
        self::assertTrue($tooMany->isFailure());
        self::assertArrayNotHasKey('items', $tooMany->getOutput());
        self::assertArrayNotHasKey('items', $overflow->getOutput());
        $hidden = $bounded->execute($this->context, [
            'report_mode' => 'query',
            'query' => 'FROM product_visits SHOW views GROUP BY day HAVING views > 10000 '
                . 'SINCE 2024-06-07 UNTIL 2024-06-08 LIMIT 1 OFFSET 50',
        ]);
        self::assertTrue($hidden->isFailure());
        self::assertStringContainsString('shorter period', (string) $hidden->getError());
    }

    /**
     * @magentoConfigFixture default/reports/options/enabled 1
     * @magentoConfigFixture default/reports/options/product_view_enabled 0
     */
    public function testTheActionNeverEnablesReportsForTheShop(): void
    {
        $setup = $this->report->getMissingSetup();
        self::assertSame('Magento_Reports::reports', $setup['resource']);
        self::assertSame('adminhtml/system_config/edit/section/reports/from_workflows/1', $setup['path']);
        self::assertNotEmpty($this->report->findConfigProblems(self::RANGE));
        $result = $this->report->simulate($this->context, self::RANGE);
        self::assertTrue($result->isFailure());
        self::assertStringContainsString('reporting is off', (string) $result->getError());
    }

    /** @param array<string,int> $changes */
    private function view(string $when, array $changes = []): void
    {
        $local = new \DateTimeImmutable('2024-06-' . $when, $this->zone);
        $this->db()->insert($this->table('report_event'), $changes + [
            'store_id' => $this->store, 'subject_id' => 839234, 'subtype' => 1, 'event_type_id' => 1,
            'object_id' => 837, 'logged_at' => $local->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        ]);
    }
}

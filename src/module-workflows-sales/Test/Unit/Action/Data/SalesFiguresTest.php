<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Test\Unit\Action\Data;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Model\Math\Decimal;
use MageOS\Workflows\Model\Search\RecordSource;
use MageOS\Workflows\Model\Search\SearchException;
use MageOS\Workflows\Model\Text\ShopFormats;
use MageOS\Workflows\Test\Unit\Stub\StubRecordSearch;
use MageOS\Workflows\Test\Unit\Stub\StubScopeConfig;
use MageOS\Workflows\Test\Unit\Stub\StubStoreManager;
use MageOS\Workflows\Test\Unit\Stub\StubTimezone;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use MageOS\WorkflowsSales\Action\Data\SalesFigures;
use MageOS\WorkflowsSales\Model\Search\OrderSource;
use PHPUnit\Framework\TestCase;

class SalesFiguresTest extends TestCase
{
    /**
     * @return array<int, mixed>|string the conditions of the search, or why there was none
     */
    private function search(array $config): array|string
    {
        $search = new class extends StubRecordSearch {
            public ?string $conditions = null;

            public function createSelect(
                RecordSource $source,
                string $conditions,
                array $websiteIds = [],
                array $used = []
            ): Select {
                $this->conditions = $conditions;
                throw new SearchException('Far enough');
            }

            public function getTimezone(array $websiteIds): \DateTimeZone
            {
                return new \DateTimeZone($websiteIds === [0] ? '+14:00' : '-12:00');
            }
        };
        $action = new SalesFigures(
            $search,
            (new \ReflectionClass(OrderSource::class))->newInstanceWithoutConstructor(),
            new Decimal(),
            new StubScopeConfig([]),
            new ShopFormats(new StubTimezone(), new StubScopeConfig([]), new StubStoreManager()),
            (new \ReflectionClass(ResourceConnection::class))->newInstanceWithoutConstructor()
        );
        $result = $action->execute(new ExecutionContext(new WorkflowExecutionStub('u', 1, 1)), $config);
        return $search->conditions !== null
            ? json_decode($search->conditions, true)['conditions']
            : (string) $result->getError();
    }

    public function testConditionsAreAddedToThePeriod(): void
    {
        $own = ['attribute' => 'store_id', 'operator' => '==', 'value' => '1'];
        $conditions = $this->search(['period' => 'today', 'conditions' => json_encode($own)]);
        $this->assertSame(['created_at', 'created_at', 'state', 'store_id'], array_column($conditions, 'attribute'));

        // An editor without conditions may send any of these
        foreach (['', '[]', '{}'] as $none) {
            $this->assertCount(3, $this->search(['period' => 'today', 'conditions' => $none]), $none);
        }
    }

    public function testARestrictedPreviewDoesNotReadEitherPeriod(): void
    {
        $action = new SalesFigures(
            new StubRecordSearch([], false),
            (new \ReflectionClass(OrderSource::class))->newInstanceWithoutConstructor(),
            new Decimal(),
            new StubScopeConfig([]),
            new ShopFormats(new StubTimezone(), new StubScopeConfig([]), new StubStoreManager()),
            (new \ReflectionClass(ResourceConnection::class))->newInstanceWithoutConstructor()
        );
        $ctx = new ExecutionContext(new WorkflowExecutionStub('u', 1, 1));
        $result = $action->simulate($ctx, ['period' => 'last_7_days', 'comparison' => 'previous_period']);
        $this->assertTrue($result->isFailure());
        $this->assertSame([], $result->getOutput());
        $this->assertSame('', $action->summarizeResult([]));
    }

    public function testThePickerOffersOnlyFiguresTheSelectedReportProduces(): void
    {
        $action = (new \ReflectionClass(SalesFigures::class))->newInstanceWithoutConstructor();
        $one = $action->getConfiguredOutputFields([]);
        $this->assertSame($one, $action->getConfiguredOutputFields(['comparison' => 'none']));
        $this->assertTrue(isset($one['items'], $one['revenue'], $one['after_refunds']));
        $this->assertFalse(isset($one['comparison_from']));
        $this->assertFalse(isset($one['revenue_change']));
        $two = $action->getConfiguredOutputFields(['comparison' => 'previous_period']);
        $this->assertSame($action->getOutputFields(), $two);
        $this->assertTrue(isset($two['comparison_from'], $two['revenue_change'], $two['after_refunds_change']));
    }

    public function testTodayIsADayOfTheWebsite(): void
    {
        $this->assertSame(
            (new \DateTimeImmutable('now', new \DateTimeZone('+14:00')))->format('Y-m-d'),
            $this->search(['period' => 'today'])[0]['value']
        );
    }

    public function testOtherDates(): void
    {
        $custom = ['period' => 'custom', 'from' => '2026-12-01', 'to' => '2026-12-24'];
        $this->assertSame(
            ['2026-12-01', '2026-12-24'],
            array_slice(array_column($this->search($custom), 'value'), 0, 2)
        );
        $this->assertStringContainsString('Enter the first', $this->search(['to' => ''] + $custom));
        $this->assertStringContainsString('after the last', $this->search(['from' => '2026-12-31'] + $custom));
        $this->assertStringContainsString('Choose a period', $this->search(['period' => 'someday']));
    }
}

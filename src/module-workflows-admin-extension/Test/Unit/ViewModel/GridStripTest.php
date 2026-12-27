<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminExtension\Test\Unit\ViewModel;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Module\Manager as ModuleManager;
use MageOS\Workflows\Test\Unit\Stub\RecordingResourceConnection;
use MageOS\Workflows\Test\Unit\Stub\StubPauseSwitch;
use MageOS\Workflows\Test\Unit\Stub\StubScopeConfig;
use MageOS\WorkflowsAdminExtension\Model\WorkflowCountProvider;
use MageOS\WorkflowsAdminExtension\Test\Unit\Stub\FakeAuthorization;
use MageOS\WorkflowsAdminExtension\Test\Unit\Stub\FakeEntityTypeMetadataProvider;
use MageOS\WorkflowsAdminExtension\Test\Unit\Stub\RecordingUrlBuilder;
use MageOS\WorkflowsAdminExtension\ViewModel\GridStrip;
use MageOS\WorkflowsAdminUi\Model\EditorUrl;
use PHPUnit\Framework\TestCase;

/**
 * GridStrip is the render gate and link builder for the grid strip. The gating
 * matrix is the load-bearing behavior: a feature bolted onto native admin pages
 * must stay invisible when the toggle is off, when the admin can't view
 * workflows, or when there is nothing worth showing. The link builder must
 * link to the workflows for this kind of record.
 */
class GridStripTest extends TestCase
{
    private const CONFIG_EXPOSE = 'mageos_workflows/general/expose_on_entity_grids';

    /**
     * @param array{enabled:int, total:int} $counts
     */
    private function countProvider(array $counts): WorkflowCountProvider
    {
        return new class ($counts) extends WorkflowCountProvider {
            /**
             * @param array{enabled:int, total:int} $counts
             */
            public function __construct(private readonly array $counts)
            {
                // Deliberately bypasses the parent constructor: this stub never
                // queries, it just returns the counts the test fixed.
            }

            public function getCounts(string $entityType): array
            {
                return $this->counts;
            }
        };
    }

    /**
     * @param array{enabled:int, total:int} $counts
     * @param array<string, bool> $acl
     */
    private function gridStrip(
        array $counts,
        array $acl,
        bool $toggleOn = true,
        ?RecordingUrlBuilder $url = null,
        ?ResourceConnection $resource = null,
        bool $isPaused = false
    ): GridStrip {
        return new GridStrip(
            $this->countProvider($counts),
            new FakeEntityTypeMetadataProvider(['sales_order' => 'Orders', 'customer' => 'Customers']),
            new FakeAuthorization($acl),
            new StubScopeConfig([self::CONFIG_EXPOSE => $toggleOn]),
            $url ??= new RecordingUrlBuilder(),
            new EditorUrl($url, new class () extends ModuleManager {
                public function __construct()
                {
                }

                public function isEnabled($moduleName)
                {
                    return true;
                }
            }, new FakeAuthorization($acl)),
            $resource ?? new RecordingResourceConnection(),
            new StubPauseSwitch($isPaused)
        );
    }

    public function testHiddenWhenToggleOff(): void
    {
        $strip = $this->gridStrip(
            ['enabled' => 3, 'total' => 5],
            ['MageOS_Workflows::view' => true, 'MageOS_Workflows::manage' => true],
            false
        );

        $this->assertFalse($strip->shouldRender('sales_order'));
    }

    public function testHiddenWithoutViewAcl(): void
    {
        $strip = $this->gridStrip(
            ['enabled' => 3, 'total' => 5],
            ['MageOS_Workflows::view' => false, 'MageOS_Workflows::manage' => true]
        );

        $this->assertFalse($strip->shouldRender('sales_order'));
    }

    public function testHiddenWhenZeroCountsAndCannotManage(): void
    {
        $strip = $this->gridStrip(
            ['enabled' => 0, 'total' => 0],
            ['MageOS_Workflows::view' => true, 'MageOS_Workflows::manage' => false]
        );

        $this->assertFalse($strip->shouldRender('sales_order'), 'Nothing to view and nothing to create => hidden');
    }

    public function testShownWhenZeroCountsButCanManage(): void
    {
        $strip = $this->gridStrip(
            ['enabled' => 0, 'total' => 0],
            ['MageOS_Workflows::view' => true, 'MageOS_Workflows::manage' => true]
        );

        // The discoverability case: no workflows yet, but the admin can create one.
        $this->assertTrue($strip->shouldRender('sales_order'));
    }

    public function testShownWhenNonzeroWithViewOnly(): void
    {
        $strip = $this->gridStrip(
            ['enabled' => 2, 'total' => 4],
            ['MageOS_Workflows::view' => true, 'MageOS_Workflows::manage' => false]
        );

        $this->assertTrue($strip->shouldRender('sales_order'));
        $this->assertFalse($strip->canManage());
        $this->assertSame(2, $strip->getEnabledCount('sales_order'));
        $this->assertSame(4, $strip->getTotalCount('sales_order'));
    }

    public function testTheLinkShowsTheWorkflowsOfTheSentence(): void
    {
        foreach ([
            [1, ['entity_type' => ['sales_order'], 'status' => [1]]],
            [0, ['entity_type' => ['sales_order']]],
        ] as [$enabled, $filters]) {
            $url = new RecordingUrlBuilder();
            $strip = $this->gridStrip(
                ['enabled' => $enabled, 'total' => 3],
                ['MageOS_Workflows::view' => true],
                true,
                $url
            );

            $strip->getViewUrl('sales_order');

            // Under _query: Magento\Framework\Url drops an array among the other parameters
            $this->assertSame(
                ['route' => 'mageos_workflows/workflow/index', 'params' => ['_query' => ['filters' => $filters]]],
                $url->calls[0]
            );
        }
    }

    public function testSaysHowManyWaitForADecision(): void
    {
        foreach ([
            [0, ''],
            [1, '1 waits for a decision'],
            [3, '3 wait for a decision'],
        ] as [$count, $expected]) {
            $resource = new RecordingResourceConnection();
            $resource->answers = [$count];
            $strip = $this->gridStrip(['enabled' => 1, 'total' => 1], [], true, null, $resource);

            $this->assertSame($expected, $strip->getDecisions('sales_order'));
        }
    }

    public function testSaysHowManyAreOnInASentence(): void
    {
        foreach ([
            [0, 'sales_order', 'No workflow is on for orders'],
            [1, 'customer', '1 workflow is on for customers'],
            [3, 'sales_order', '3 workflows are on for orders'],
            [2, 'rma', '2 workflows are on for "rma"'],
        ] as [$enabled, $entityType, $expected]) {
            $strip = $this->gridStrip(['enabled' => $enabled, 'total' => 3], ['MageOS_Workflows::view' => true]);

            $this->assertSame($expected, $strip->getSummary($entityType));
        }
    }

    public function testSaysThatAllArePaused(): void
    {
        $getSummary = fn (int $enabled): string => $this
            ->gridStrip(['enabled' => $enabled, 'total' => 3], [], true, null, null, true)
            ->getSummary('sales_order');

        $this->assertSame('All workflows are paused', $getSummary(2));
        $this->assertSame('No workflow is on for orders', $getSummary(0));
    }

    public function testCreateUrlPassesEntityTypeParam(): void
    {
        $url = new RecordingUrlBuilder();
        $strip = $this->gridStrip(
            ['enabled' => 0, 'total' => 0],
            ['MageOS_Workflows::view' => true, 'MageOS_Workflows::manage' => true],
            true,
            $url
        );

        $strip->getCreateUrl('customer');

        $call = $url->calls[0];
        $this->assertSame('mageos_workflows_canvas/canvas/edit', $call['route']);
        $this->assertSame('customer', $call['params']['entity_type']);
    }
}

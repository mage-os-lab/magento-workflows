<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Test\Unit\Ui\Component\Listing\Column;

use MageOS\Workflows\Model\Execution\RunSummary;
use MageOS\WorkflowsAdminUi\Ui\Component\Listing\Column\ExecutionState;
use PHPUnit\Framework\TestCase;

class ExecutionStateTest extends TestCase
{
    public function testAsksOnceForTheWholePage(): void
    {
        $summary = new class extends RunSummary {
            /** @var int[][] */
            public array $calls = [];

            public function __construct()
            {
            }

            public function get(array $executionIds): array
            {
                $this->calls[] = $executionIds;

                return [7 => ['level' => 'nothing', 'text' => 'The order is on hold already.']];
            }
        };
        $column = (new \ReflectionClass(ExecutionState::class))->newInstanceWithoutConstructor();
        (new \ReflectionProperty(ExecutionState::class, 'runSummary'))->setValue($column, $summary);
        $rows = $column->prepareDataSource(
            ['data' => ['items' => [
                ['execution_id' => '7', 'status' => 'complete'],
                ['execution_id' => '8', 'status' => 'waiting', 'waiting_for' => 'retry'],
            ]]]
        )['data']['items'];

        $this->assertSame([[7, 8]], $summary->calls);
        $this->assertSame(['The order is on hold already.', ''], array_column($rows, 'note'));
        $this->assertSame(['nothing', 'retrying'], array_column($rows, 'state'));
        $this->assertSame(['Nothing to do', 'Trying again'], array_column($rows, 'state_label'));
    }
}

<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Execution;

use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Definition\StepNames;
use MageOS\Workflows\Model\Execution\StepOutcome;
use MageOS\Workflows\Test\Unit\Stub\StubTriggerRegistry;
use PHPUnit\Framework\TestCase;

class StepOutcomeTest extends TestCase
{
    public function testSaysWhyNothingCameAfterAStep(): void
    {
        $check = ['label' => 'Total', 'operator' => 'is more than', 'expected' => '300', 'actual' => '287',
            'matched' => false];
        $branch = ['type' => 'branch', 'on_true' => null, 'on_false' => null];
        $switch = ['type' => 'switch', 'cases' => [['key' => 'x1', 'label' => 'VIP', 'next' => null]], 'default' => null];
        $loop = ['type' => 'foreach', 'list' => 'steps.b.items', 'body' => null, 'next' => null];

        foreach ([
            'no' => [$branch, ['result' => false, 'checks' => [$check]],
                'Didn\'t match: Total is more than 300 (it was 287)'],
            'no, without details' => [$branch, ['result' => false], 'The conditions didn\'t match.'],
            'yes' => [$branch, ['result' => true, 'checks' => []],
                'No step comes after "Check a condition", and it was met.'],
            'no path' => [$switch, ['matched' => null, 'checks' => ['x1' => [$check], 'x2' => [$check]]],
                'Didn\'t match: Total is more than 300 (it was 287)'],
            'an empty path' => [$switch, ['matched' => 'x1'], 'No step comes after the path "VIP".'],
            'too late' => [['type' => 'wait', 'config' => ['event' => 'e', 'timeout' => 'P1D']], ['resolution' => 'timeout'],
                'What it waited for didn\'t happen in time.'],
            'an empty list' => [$loop, ['output' => ['count' => 0]], 'There were no items.'],
            'items without work' => [$loop, ['output' => ['count' => 3]],
                'There was nothing to do for any of the 3 items.'],
            'a run from before' => [$branch, [], ''],
        ] as $case => [$step, $result, $expected]) {
            $definition = Definition::fromArray(['schema' => 5, 'entry' => 'a', 'steps' => ['a' => $step]]);
            $this->assertSame($expected, $this->outcome()->describeEnd($definition, 'a', $result), $case);
        }
    }

    public function testLeavesOutConditionsThatMadeNoDifference(): void
    {
        $check = ['operator' => 'is', 'expected' => '1', 'matched' => false];

        $this->assertSame('Didn\'t match: Country is 1 (it was empty)', StepOutcome::describeChecks([
            ['label' => 'Another way in the same group', 'group_matched' => true] + $check,
            ['label' => 'Never looked at', 'checked' => false] + $check,
            ['label' => 'Fits', 'matched' => true] + $check,
            ['label' => 'Country', 'actual' => null] + $check,
        ]));
    }

    private function outcome(): StepOutcome
    {
        $pool = new ActionPool();

        return new StepOutcome($pool, new StepNames($pool, new StubTriggerRegistry()));
    }
}

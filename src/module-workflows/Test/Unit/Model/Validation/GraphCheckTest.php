<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Validation;

use MageOS\Workflows\Model\Validation\Check\GraphCheck;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationSubject;
use PHPUnit\Framework\TestCase;

class GraphCheckTest extends TestCase
{
    private function check(array $definition): array
    {
        return (new GraphCheck())->check(
            new ValidationSubject((string) json_encode($definition)),
            new ValidationContext()
        );
    }

    private function codes(array $messages): array
    {
        return array_map(static fn ($m) => $m->getCode(), $messages);
    }

    public function testCleanLinearGraphYieldsNoMessages(): void
    {
        $messages = $this->check([
            'schema' => 1,
            'entry' => 's1',
            'steps' => [
                's1' => ['type' => 'action', 'action' => 'a.b', 'next' => 's2'],
                's2' => ['type' => 'stop'],
            ],
        ]);

        $this->assertSame([], $messages);
    }

    public function testCycleReachableFromEntryIsError(): void
    {
        $messages = $this->check([
            'schema' => 1,
            'entry' => 's1',
            'steps' => [
                's1' => ['type' => 'action', 'action' => 'a.b', 'next' => 's2'],
                's2' => ['type' => 'action', 'action' => 'a.b', 'next' => 's1'],
            ],
        ]);

        $this->assertCount(1, $messages);
        $this->assertSame(GraphCheck::CODE_CYCLE, $messages[0]->getCode());
        $this->assertSame('error', $messages[0]->getSeverity());
        $this->assertSame('s2', $messages[0]->getStepKey());
        $this->assertSame('next', $messages[0]->getEdge());
    }

    public function testALongWorkflowIsChecked(): void
    {
        $steps = [];
        for ($i = 1; $i <= 5000; $i++) {
            $steps['s' . $i] = ['type' => 'action', 'action' => 'a.b', 'next' => 's' . ($i + 1)];
        }
        $steps['s5001'] = ['type' => 'action', 'action' => 'a.b', 'next' => 's1'];
        $before = memory_get_peak_usage();
        $messages = $this->check(['schema' => 1, 'entry' => 's1', 'steps' => $steps]);

        $this->assertSame([GraphCheck::CODE_CYCLE], $this->codes($messages));
        $this->assertTrue(memory_get_peak_usage() - $before < 100 * 1024 * 1024);
    }

    public function testTwoPathsToTheSameStepAreNoCycle(): void
    {
        $messages = $this->check([
            'schema' => 1,
            'entry' => 's1',
            'steps' => [
                's1' => ['type' => 'branch', 'on_true' => 's2', 'on_false' => 's3'],
                's2' => ['type' => 'action', 'action' => 'a.b', 'next' => 's4'],
                's3' => ['type' => 'action', 'action' => 'a.b', 'next' => 's4'],
                's4' => ['type' => 'action', 'action' => 'a.b', 'next' => null],
            ],
        ]);

        $this->assertFalse(in_array(GraphCheck::CODE_CYCLE, $this->codes($messages), true));
    }

    public function testSelfLoopIsCycleError(): void
    {
        $messages = $this->check([
            'schema' => 1,
            'entry' => 's1',
            'steps' => [
                's1' => ['type' => 'action', 'action' => 'a.b', 'next' => 's1'],
            ],
        ]);

        $this->assertSame([GraphCheck::CODE_CYCLE], $this->codes($messages));
    }

    public function testUnreachableStepIsWarning(): void
    {
        $messages = $this->check([
            'schema' => 1,
            'entry' => 's1',
            'steps' => [
                's1' => ['type' => 'stop'],
                'orphan' => ['type' => 'stop'],
            ],
        ]);

        $this->assertCount(1, $messages);
        $this->assertSame(GraphCheck::CODE_UNREACHABLE_STEP, $messages[0]->getCode());
        $this->assertSame('warning', $messages[0]->getSeverity());
        $this->assertSame('orphan', $messages[0]->getStepKey());
    }

    public function testBothEdgesNullBranchIsWarningNotError(): void
    {
        // The degenerate assembler output: the form's last-row branch has
        // on_true = on_false = null. It must stay re-savable.
        $messages = $this->check([
            'schema' => 1,
            'entry' => 's1',
            'steps' => [
                's1' => ['type' => 'branch', 'on_true' => null, 'on_false' => null],
            ],
        ]);

        $this->assertSame([GraphCheck::CODE_DEAD_EDGE], $this->codes($messages));
        $this->assertSame('warning', $messages[0]->getSeverity());
    }

    public function testAllNullSwitchEdgesIsWarning(): void
    {
        $messages = $this->check([
            'schema' => 3,
            'entry' => 's1',
            'steps' => [
                's1' => [
                    'type' => 'switch',
                    'cases' => [['key' => 'only', 'next' => null]],
                    'default' => null,
                ],
            ],
        ]);

        $this->assertSame([GraphCheck::CODE_DEAD_EDGE], $this->codes($messages));
    }

    public function testEmptyDefinitionYieldsNoMessages(): void
    {
        $this->assertSame([], $this->check(['schema' => 1, 'steps' => [], 'entry' => null]));
    }

    public function testUnparseableDefinitionYieldsNoMessages(): void
    {
        $messages = (new GraphCheck())->check(
            new ValidationSubject('{not json'),
            new ValidationContext()
        );

        $this->assertSame([], $messages);
    }

    public function testSwitchFixtureGraphIsClean(): void
    {
        $fixture = json_decode(
            (string) file_get_contents(__DIR__ . '/../../../../../../spec/fixtures/multi-region-order-routing.json'),
            true
        );

        $messages = $this->check($fixture['definition']);

        $this->assertSame([], $messages);
    }
}

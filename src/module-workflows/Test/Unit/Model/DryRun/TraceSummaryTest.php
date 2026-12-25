<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\DryRun;

use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Definition\StepNames;
use MageOS\Workflows\Model\DryRun\Trace;
use MageOS\Workflows\Model\DryRun\TraceStep;
use MageOS\Workflows\Model\DryRun\TraceStepStatus;
use MageOS\Workflows\Model\DryRun\TraceSummary;
use MageOS\Workflows\Model\Execution\StepOutcome;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\Workflows\Test\Unit\Stub\StubAction;
use MageOS\Workflows\Test\Unit\Stub\StubTriggerRegistry;
use PHPUnit\Framework\TestCase;

class TraceSummaryTest extends TestCase
{
    private const CHECK = ['label' => 'Order Total', 'operator' => 'is more than', 'expected' => '$300.00',
        'actual' => '$39.00', 'matched' => false];

    public function testSaysWhatWouldHappen(): void
    {
        $this->assertSummary('runs', 'This would happen: Hold Order, Send Email.', [
            $this->step('hold'), $this->step('mail'),
        ]);
        $this->assertSummary('runs', 'This would happen: Send Email. Nothing to do: Hold Order: Already on hold.', [
            $this->step('hold', TraceStepStatus::SKIPPED, output: ['reason' => 'Already on hold']), $this->step('mail'),
        ]);
        $this->assertSummary('runs', 'This would happen: Send Email. Nothing to do: Hold Order: Already on hold!', [
            $this->step('hold', TraceStepStatus::SKIPPED, output: ['reason' => 'Already on hold!']), $this->step('mail'),
        ]);
        $this->assertSummary('runs', 'This would happen: Ask for approval. What happens then depends on "Ask for approval".', [
            $this->step('ask', timing: true), $this->step('mail', path: 'p2'),
        ]);
    }

    public function testSaysWhyNothingWouldHappen(): void
    {
        $reason = 'Nothing would happen. Didn\'t match: Order Total is more than $300.00 (it was $39.00)';
        $this->assertSummary('nothing', $reason, [
            $this->step('check', output: ['result' => false, 'checks' => [self::CHECK]], edge: 'on_false'),
        ]);
        $this->assertSummary('nothing', $reason, new Trace([], [], [], [], true, false, null, [self::CHECK]));
        $this->assertSummary(
            'nothing',
            'Nothing would happen. This cart was already ordered. The steps show what would happen otherwise.',
            new Trace([], [], [], [$this->step('mail')], obstacle: 'This cart was already ordered.')
        );
        $this->assertSummary('nothing', 'Nothing would happen. Hold Order: Already on hold', [
            $this->step('hold', TraceStepStatus::SKIPPED, output: ['reason' => 'Already on hold']),
        ]);
    }

    public function testAProblemComesFirst(): void
    {
        $fails = fn (string $path): TraceStep => $this->step('hold', TraceStepStatus::WOULD_FAIL, $path)
            ->setError('It was shipped.');

        $this->assertSummary('problem', 'It would stop at Hold Order: It was shipped.', [
            $this->step('mail'), $fails('p1'),
        ]);
        $this->assertSummary('problem', 'On one of the paths it would stop at Hold Order: It was shipped.', [
            $this->step('ask', timing: true), $fails('p3'),
        ]);
        $this->assertSummary('problem', 'There is no record with the ID 5.', new Trace([], [], [
            ValidationMessage::error('X', 'There is no record with the ID 5.'),
        ]));
    }

    /**
     * @param Trace|TraceStep[] $trace
     */
    private function assertSummary(string $result, string $headline, Trace|array $trace): void
    {
        $pool = new ActionPool([
            'order.hold' => new StubAction('order.hold', 'Hold Order'),
            'notify.email' => new StubAction('notify.email', 'Send Email'),
        ]);
        $names = new StepNames($pool, new StubTriggerRegistry());
        $definition = (string) json_encode(['schema' => 5, 'entry' => 'hold', 'steps' => [
            'hold' => ['type' => 'action', 'action' => 'order.hold', 'next' => null],
            'mail' => ['type' => 'action', 'action' => 'notify.email', 'next' => null],
            'check' => ['type' => 'branch', 'on_true' => null, 'on_false' => null],
            'ask' => ['type' => 'approval', 'config' => ['title' => 'Ok?', 'timeout' => 'P1D'], 'on_approved' => null,
                'on_rejected' => null, 'on_timeout' => null],
        ]]);

        $this->assertSame(
            ['result' => $result, 'headline' => $headline],
            (new TraceSummary(new StepOutcome($pool, $names), $names))->get(
                is_array($trace) ? new Trace([], [], [], $trace) : $trace,
                $definition
            )
        );
    }

    /**
     * @param array<string, mixed> $output
     */
    private function step(
        string $key,
        TraceStepStatus $status = TraceStepStatus::WOULD_RUN,
        string $path = 'p1',
        array $output = [],
        ?string $edge = null,
        bool $timing = false
    ): TraceStep {
        $step = new TraceStep(
            $key,
            '',
            $status,
            timing: $timing ? ['resume_at' => '2026-01-01 00:00:00', 'clamped' => false, 'timezone' => 'UTC'] : null,
            edgeTaken: $edge,
            output: $output
        );
        $step->addPathId($path);

        return $step;
    }
}

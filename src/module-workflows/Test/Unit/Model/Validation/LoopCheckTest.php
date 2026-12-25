<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Validation;

use MageOS\Workflows\Model\Validation\Check\LoopCheck;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationSubject;
use PHPUnit\Framework\TestCase;

class LoopCheckTest extends TestCase
{
    /**
     * @param array<string, array<string, mixed>> $steps changes to a valid loop
     * @return array<int, array{0: string, 1: ?string}> code and step of each finding
     */
    private function findings(array $steps, string $entry = 'find'): array
    {
        $steps = array_replace([
            'find' => ['type' => 'action', 'action' => 'data.find_orders', 'next' => 'loop'],
            'loop' => ['type' => 'foreach', 'list' => 'steps.find.items', 'body' => 'hold', 'next' => 'mail'],
            'hold' => ['type' => 'action', 'action' => 'order.hold', 'next' => null],
            'mail' => ['type' => 'action', 'action' => 'notify.email', 'next' => null],
        ], $steps);
        $messages = (new LoopCheck())->check(
            new ValidationSubject((string) json_encode(['schema' => 5, 'entry' => $entry, 'steps' => $steps]), null),
            new ValidationContext()
        );
        return array_map(static fn ($message): array => [$message->getCode(), $message->getStepKey()], $messages);
    }

    public function testAProperLoopHasNoFindings(): void
    {
        $this->assertSame([], $this->findings([]));
        $this->assertSame([], $this->findings([
            'loop' => ['type' => 'foreach', 'list' => 'trigger.items', 'body' => 'hold', 'next' => null],
        ]));
    }

    public function testTheListMustBeChosenAndExistBeforeTheLoop(): void
    {
        $loop = ['type' => 'foreach', 'body' => 'hold', 'next' => 'mail'];
        $this->assertSame([[LoopCheck::CODE_LIST_MISSING, 'loop']], $this->findings(['loop' => $loop]));
        foreach (['item.options', 'secrets.key', '{{ trigger.items }}', 'trigger', 'steps.gone.items',
            'steps.mail.items', 'steps.hold.items', 'steps.loop.errors'] as $list) {
            $this->assertSame(
                [[LoopCheck::CODE_LIST_UNAVAILABLE, 'loop']],
                $this->findings(['loop' => $loop + ['list' => $list]]),
                $list
            );
        }
    }

    public function testWaitingApprovalsAndLoopsAreNotAllowedInside(): void
    {
        $forbidden = [
            ['type' => 'delay', 'config' => ['duration' => 'PT1H']],
            ['type' => 'wait', 'config' => ['event' => 'sales.order.paid', 'timeout' => 'P1D']],
            ['type' => 'approval', 'config' => ['title' => 'Ok?', 'timeout' => 'P1D']],
            ['type' => 'foreach', 'list' => 'trigger.items', 'body' => null, 'next' => null],
        ];
        foreach ($forbidden as $step) {
            $this->assertTrue(
                in_array([LoopCheck::CODE_STEP_FORBIDDEN, 'hold'], $this->findings(['hold' => $step]), true),
                $step['type']
            );
        }
    }

    public function testABodyThatLeadsOutOfTheLoopIsRefused(): void
    {
        $this->assertSame(
            [[LoopCheck::CODE_STEP_SHARED, 'mail']],
            $this->findings(['hold' => ['type' => 'action', 'action' => 'order.hold', 'next' => 'mail']])
        );
    }

    public function testEnteringALoopFromOutsideIsRefused(): void
    {
        $this->assertSame(
            [[LoopCheck::CODE_STEP_SHARED, 'hold']],
            $this->findings(['mail' => ['type' => 'action', 'action' => 'notify.email', 'next' => 'hold']])
        );
    }

    public function testALoopWithoutStepsIsAWarning(): void
    {
        $this->assertSame(
            [[LoopCheck::CODE_EMPTY, 'loop']],
            $this->findings(['loop' => ['type' => 'foreach', 'list' => 'trigger.items', 'body' => null, 'next' => null]])
        );
    }
}

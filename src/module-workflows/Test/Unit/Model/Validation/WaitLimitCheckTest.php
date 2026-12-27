<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Validation;

use MageOS\Workflows\Model\Engine\DelayCalculator;
use MageOS\Workflows\Model\Validation\Check\WaitLimitCheck;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationSubject;
use MageOS\Workflows\Model\Validation\WaitLimit;
use MageOS\Workflows\Test\Unit\Stub\StubScopeConfig;
use PHPUnit\Framework\TestCase;

class WaitLimitCheckTest extends TestCase
{
    public function testALongerWaitThanAllowedIsRefusedWithTheLimit(): void
    {
        $steps = [
            'delay' => ['type' => 'delay', 'config' => ['duration' => 'P9999D']],
            'wait' => ['type' => 'wait', 'config' => ['event' => 'sales.order.paid', 'timeout' => 'P2Y']],
            'ask' => ['type' => 'approval', 'config' => ['title' => 'OK?', 'timeout' => 'P366D']],
            // 300 working days are 60 weeks
            'work' => ['type' => 'delay', 'config' => ['duration' => 'P300D', 'business_days' => true]],
        ];
        $messages = $this->check($steps);

        $this->assertSame(
            ['delay', 'wait', 'ask', 'work'],
            array_map(static fn ($message): ?string => $message->getStepKey(), $messages)
        );
        $this->assertSame('A step can wait for 365 days at most. Choose a shorter time.', $messages[0]->getMessage());
        $this->assertSame([], $this->check($steps, false), 'It may be finished later');
        $this->assertSame([], $this->check($steps, true, '20000'));
    }

    public function testAYearAndTheLastDayAreFine(): void
    {
        $this->assertSame([], $this->check([
            'a' => ['type' => 'delay', 'config' => ['duration' => 'P1Y']],
            'b' => ['type' => 'delay', 'config' => ['duration' => 'P365D', 'at' => '18:00']],
            'c' => ['type' => 'action', 'action' => 'x', 'config' => ['duration' => 'P9999D']],
        ]));
    }

    public function testTheLimitIncludesTimeOnEitherSideOfTheFirstFollowingWait(): void
    {
        $steps = [
            'first' => $this->delay('P60D', 'follow'),
            'follow' => $this->delay('P31D', 'extra', true),
            'extra' => $this->delay('PT1S'),
        ];
        $messages = $this->check($steps);
        $this->assertSame(['extra'], array_map(static fn ($message) => $message->getStepKey(), $messages));
        $this->assertSame('WAIT_PATH_TOO_LONG', $messages[0]->getCode());
        $this->assertStringContainsString('91 days', $messages[0]->getMessage());
        $this->assertSame([], $this->check($steps, false));
        $this->assertSame([], $this->check($steps, true, '', '92'));
        $steps['follow']['config']['follow_changes'] = false;
        $this->assertSame([], $this->check($steps), 'Existing pinned workflows keep the per-step limit');
        $steps['extra']['config']['follow_changes'] = true;
        $this->assertSame('extra', $this->check($steps)[0]->getStepKey());
    }

    public function testAJoinKeepsLongerPinnedAndShorterFollowingPathsSeparate(): void
    {
        $steps = [
            'split' => ['type' => 'branch', 'conditions_serialized' => null, 'on_true' => 'left', 'on_false' => 'right'],
            'tail' => $this->delay('P1D'),
            'left' => $this->delay('P90D', 'tail', true),
            'right' => $this->delay('P150D', 'tail'),
            'loose' => $this->delay('P123D', null, true),
        ];
        $this->assertSame([], $this->check($steps));
        $steps['tail']['config']['follow_changes'] = true;
        $this->assertSame('tail', $this->check($steps)[0]->getStepKey());
        $steps['right'] = $this->delay('P90D', 'tail', true);
        $this->assertSame([], $this->check($steps), 'Two alternatives never run one after the other');
        $steps['tail']['config']['duration'] = 'PT25H';
        $this->assertSame(1, count($this->check($steps)), 'Report the shared step once');
    }

    public function testOnlyTimedDelaysCountAndEveryFiveWorkingDaysIncludeAWeekend(): void
    {
        $steps = [
            'first' => $this->delay('P60D', 'event', true),
            'event' => ['type' => 'wait', 'config' => ['event' => 'sales.order.paid', 'timeout' => 'P60D'],
                'on_event' => 'work', 'on_timeout' => null],
            'work' => $this->delay('P5D'),
        ];
        $steps['work']['config']['business_days'] = true;
        $this->assertSame([], $this->check($steps, true, '365', '67'));
        $this->assertSame('work', $this->check($steps, true, '365', '66')[0]->getStepKey());
    }

    public function testManyRejoiningBranchesUseTheLongestPathOnly(): void
    {
        $steps = [];
        for ($i = 0; $i < 40; ++$i) {
            $steps['branch' . $i] = ['type' => 'branch', 'conditions_serialized' => null,
                'on_true' => 'left' . $i, 'on_false' => 'right' . $i];
            $next = $i === 39 ? null : 'branch' . ($i + 1);
            $steps['left' . $i] = $this->delay('P2D', $next, true);
            $steps['right' . $i] = $this->delay('P1D', $next);
        }
        $this->assertSame([], $this->check($steps));
        $this->assertSame('left39', $this->check($steps, true, '365', '79')[0]->getStepKey());
    }

    /** @return array<string, mixed> */
    private function delay(string $duration, ?string $next = null, bool $follow = false): array
    {
        return ['type' => 'delay', 'config' => ['duration' => $duration, 'follow_changes' => $follow], 'next' => $next];
    }

    /**
     * @param array<string, array<string, mixed>> $steps
     * @return \MageOS\Workflows\Api\Data\ValidationMessageInterface[]
     */
    private function check(
        array $steps,
        bool $isEnabled = true,
        string $limit = '',
        string $pathLimit = ''
    ): array {
        $check = new WaitLimitCheck(new WaitLimit(
            new StubScopeConfig([
                'mageos_workflows/guards/max_delay_days' => $limit,
                'mageos_workflows/guards/max_path_delay_days' => $pathLimit,
            ]),
            new DelayCalculator()
        ));
        $definition = (string) json_encode(['schema' => 5, 'entry' => array_key_first($steps), 'steps' => $steps]);

        return $check->check(new ValidationSubject($definition, null, enabled: $isEnabled), new ValidationContext());
    }
}

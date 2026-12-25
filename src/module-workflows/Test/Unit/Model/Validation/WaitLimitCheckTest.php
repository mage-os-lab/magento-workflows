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

    /**
     * @param array<string, array<string, mixed>> $steps
     * @return \MageOS\Workflows\Api\Data\ValidationMessageInterface[]
     */
    private function check(array $steps, bool $isEnabled = true, string $limit = ''): array
    {
        $check = new WaitLimitCheck(new WaitLimit(
            new StubScopeConfig(['mageos_workflows/guards/max_delay_days' => $limit]),
            new DelayCalculator()
        ));
        $definition = (string) json_encode(['schema' => 5, 'entry' => array_key_first($steps), 'steps' => $steps]);

        return $check->check(new ValidationSubject($definition, null, enabled: $isEnabled), new ValidationContext());
    }
}

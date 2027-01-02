<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Test\Unit\Model\Execution;

use MageOS\WorkflowsAdminUi\Model\Execution\RunState;
use MageOS\WorkflowsAdminUi\Model\Source\ExecutionStatus;
use PHPUnit\Framework\TestCase;

class RunStateTest extends TestCase
{
    public function testWaitingForPeopleOrTheNextAttemptIsAStateOfItsOwn(): void
    {
        $this->assertSame('decision', RunState::of('waiting', 'approval'));
        $this->assertSame('retrying', RunState::of('waiting', 'retry'));
        $this->assertSame('waiting', RunState::of('waiting', 'time'));
        $this->assertSame('waiting', RunState::of('waiting', null));
        $this->assertSame('failed', RunState::of('failed', 'retry'));
    }

    public function testARunThatDidNothingOrNotEverythingIsntGreen(): void
    {
        $this->assertSame('complete', RunState::of('complete', null, 'done'));
        $this->assertSame('nothing', RunState::of('complete', null, 'nothing'));
        $this->assertSame('partly', RunState::of('complete', null, 'problem'));
        $this->assertSame('skipped', RunState::of('skipped', null, 'nothing'));
        $this->assertSame('Nothing to do', ExecutionStatus::getLabel('nothing'));
        $this->assertSame('Done, with errors', ExecutionStatus::getLabel('partly'));
        $this->assertSame('Done', ExecutionStatus::getLabel('complete'));
    }

    public function testEveryStateHasAWord(): void
    {
        $states = array_column((new ExecutionStatus())->toOptionArray(), 'value');

        $this->assertSame([], array_diff([...RunState::PROBLEMS, ...RunState::OPEN], $states));
    }
}

<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Test\Unit\Action\Customer;

use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Model\Action\MissingRecordException;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use MageOS\WorkflowsCustomer\Action\Customer\SetNote;
use MageOS\WorkflowsCustomer\Test\Unit\Stub\FakeCustomer;
use MageOS\WorkflowsCustomer\Test\Unit\Stub\FakeCustomerNote;
use MageOS\WorkflowsCustomer\Test\Unit\Stub\FakeCustomerRepository;
use PHPUnit\Framework\TestCase;

class SetNoteTest extends TestCase
{
    private FakeCustomerNote $note;
    private SetNote $action;

    public function setUp(): void
    {
        $this->note = new FakeCustomerNote();
        $this->action = new SetNote(new FakeCustomerRepository(new FakeCustomer()), $this->note);
    }

    public function testAddsBelowTheCurrentNoteByDefault(): void
    {
        $this->note->notes[7] = 'VIP';

        $result = $this->action->execute($this->ctx(), ['note' => 'Called']);

        $this->assertSame("VIP\nCalled", $this->note->notes[7]);
        $this->assertSame(['note' => "VIP\nCalled", 'previous_note' => 'VIP'], $result->getOutput());
    }

    public function testRunningTwiceAddsTheTextOnce(): void
    {
        $this->action->execute($this->ctx(), ['note' => 'Called']);
        $result = $this->action->execute($this->ctx(), ['note' => 'Called']);

        $this->assertSame(ActionResultInterface::STATUS_SKIPPED, $result->getStatus());
        $this->assertSame('Called', $this->note->notes[7]);
    }

    public function testComparesWholeLines(): void
    {
        $this->note->notes[7] = 'Called at 15';

        $this->assertTrue($this->action->execute($this->ctx(), ['note' => '5'])->isSuccess());
        $this->assertSame("Called at 15\n5", $this->note->notes[7]);
    }

    /**
     * MySQL would cut off the new text, and the step would look like a success.
     */
    public function testAFullNoteFails(): void
    {
        $this->note->notes[7] = str_repeat('ä', 32767);

        $result = $this->action->execute($this->ctx(), ['note' => 'Called']);

        $this->assertTrue($result->isFailure());
        $this->assertFalse($result->isRetryable());
        $this->assertSame(0, $this->note->saves);
    }

    public function testReplacesAndRemoves(): void
    {
        $this->note->notes[7] = 'VIP';

        $this->action->execute($this->ctx(), ['mode' => 'replace', 'note' => 'New']);
        $this->assertSame('New', $this->note->notes[7]);

        $this->action->execute($this->ctx(), ['mode' => 'remove', 'note' => 'ignored']);
        $this->assertSame('', $this->note->notes[7]);
    }

    public function testAnEmptyTextNeverErasesTheNote(): void
    {
        $this->note->notes[7] = 'VIP';

        foreach (['add', 'replace'] as $mode) {
            $result = $this->action->execute($this->ctx(), ['mode' => $mode, 'note' => ' ']);
            $this->assertSame(ActionResultInterface::STATUS_SKIPPED, $result->getStatus());
        }
        $this->assertSame('VIP', $this->note->notes[7]);
    }

    public function testSaysThatTheCustomerIsGone(): void
    {
        $this->expectException(MissingRecordException::class);
        (new SetNote(new FakeCustomerRepository(), $this->note))->execute($this->ctx(), ['note' => 'x']);
    }

    public function testSimulationSavesNothing(): void
    {
        $this->assertSame(
            'Change the note of Jane Doe (jane@example.com) to "x"',
            $this->action->simulate($this->ctx(), ['mode' => 'replace', 'note' => 'x'])->getOutput()['would']
        );
        $this->assertSame(0, $this->note->saves);
    }

    private function ctx(): ExecutionContext
    {
        return new ExecutionContext(new WorkflowExecutionStub(entityId: 7));
    }
}

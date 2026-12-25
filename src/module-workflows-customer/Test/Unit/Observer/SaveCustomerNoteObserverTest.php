<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Test\Unit\Observer;

use Magento\Framework\DataObject;
use Magento\Framework\Event\Observer;
use MageOS\WorkflowsCustomer\Observer\SaveCustomerNoteObserver;
use MageOS\WorkflowsCustomer\Test\Unit\Stub\FakeCustomerNote;
use PHPUnit\Framework\TestCase;

class SaveCustomerNoteObserverTest extends TestCase
{
    public function testStoresTheNoteOnlyWhenTheFormHasOne(): void
    {
        $note = new FakeCustomerNote();
        $observer = new SaveCustomerNoteObserver($note);

        $observer->execute($this->event(['firstname' => 'Jane']));
        $observer->execute($this->event(null));
        $this->assertSame(0, $note->saves);

        $observer->execute($this->event(['staff_note' => ' VIP ']));
        $this->assertSame('VIP', $note->notes[7]);

        $observer->execute($this->event(['staff_note' => '']));
        $this->assertSame('', $note->notes[7]);
    }

    private function event(?array $form): Observer
    {
        $request = new class ($form) {
            public function __construct(private readonly ?array $form)
            {
            }

            public function getParam(string $key): ?array
            {
                return $this->form;
            }
        };
        return new Observer(['request' => $request, 'customer' => new DataObject(['id' => 7])]);
    }
}

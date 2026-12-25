<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Test\Unit\Observer;

use Magento\Framework\DataObject;
use Magento\Framework\Event\Observer;
use MageOS\Tags\Model\CustomerNote;
use MageOS\Tags\Observer\SaveCustomerNoteObserver;
use PHPUnit\Framework\TestCase;

class SaveCustomerNoteObserverTest extends TestCase
{
    public function testStoresTheNoteOnlyWhenTheFormHasOne(): void
    {
        $note = new class extends CustomerNote {
            /** @var string[] */
            public array $saved = [];

            public function __construct()
            {
            }

            public function save(int $customerId, string $note): string
            {
                return $this->saved[] = $customerId . ': ' . $note;
            }
        };
        $observer = new SaveCustomerNoteObserver($note);

        $observer->execute($this->event(['firstname' => 'Jane']));
        $observer->execute($this->event(null));
        $observer->execute($this->event(['staff_note' => ['x']]));
        $this->assertSame([], $note->saved);

        $observer->execute($this->event(['staff_note' => 'Pays late']));
        $observer->execute($this->event(['staff_note' => '']));
        $this->assertSame(['7: Pays late', '7: '], $note->saved);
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

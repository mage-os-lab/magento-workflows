<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Test\Unit\Stub;

use Magento\Sales\Model\Order;
use MageOS\WorkflowsSales\Model\OrderMailer;

/**
 * Records what it was asked to send.
 */
class FakeOrderMailer extends OrderMailer
{
    /** @var array what was sent: "confirmation", a comment or a document */
    public array $sent = [];
    public bool $works = true;
    /** @var string[] */
    public array $switchedOff = [];

    public function __construct()
    {
    }

    public function isEnabled(string $group, int $storeId): bool
    {
        return !in_array($group, $this->switchedOff, true);
    }

    public function sendConfirmation(Order $order): bool
    {
        return $this->record('confirmation');
    }

    public function sendComment(Order $order, string $comment): bool
    {
        return $this->record($comment);
    }

    public function sendDocument($document): bool
    {
        return $this->record($document);
    }

    private function record(mixed $what): bool
    {
        if ($this->works) {
            $this->sent[] = $what;
        }
        return $this->works;
    }
}

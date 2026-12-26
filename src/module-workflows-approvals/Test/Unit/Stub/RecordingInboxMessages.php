<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Test\Unit\Stub;

use MageOS\WorkflowsApprovals\Model\Notification\InboxMessages;

class RecordingInboxMessages extends InboxMessages
{
    /** @var string[] */
    public array $read = [];

    public function __construct()
    {
    }

    public function markAsRead(array $uuids): void
    {
        $this->read = [...$this->read, ...$uuids];
    }
}

<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Stub;

use Magento\Framework\Notification\NotifierInterface;

/**
 * Remembers what would be in the admin's inbox.
 */
class RecordingNotifier implements NotifierInterface
{
    /** @var array<int, array{severity: string, title: string, description: string, url: string}> */
    public array $messages = [];

    public bool $isBroken = false;

    public function add($severity, $title, $description, $url = '', $isInternal = true)
    {
        if ($this->isBroken) {
            throw new \RuntimeException('inbox table gone');
        }
        $this->messages[] = compact('severity', 'title', 'description', 'url');
        return $this;
    }

    public function addCritical($title, $description, $url = '', $isInternal = true)
    {
        return $this->add('critical', $title, $description, $url);
    }

    public function addMajor($title, $description, $url = '', $isInternal = true)
    {
        return $this->add('major', $title, $description, $url);
    }

    public function addMinor($title, $description, $url = '', $isInternal = true)
    {
        return $this->add('minor', $title, $description, $url);
    }

    public function addNotice($title, $description, $url = '', $isInternal = true)
    {
        return $this->add('notice', $title, $description, $url);
    }

    public function remove($notificationId)
    {
        return $this;
    }

    public function markAsRead($notificationId)
    {
        return $this;
    }
}

<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Stub;

use Magento\Framework\MessageQueue\PublisherInterface;

class RecordingPublisher implements PublisherInterface
{
    /** @var array<int, array{0: string, 1: mixed}> topic and message */
    public array $messages = [];

    public function publish($topicName, $data)
    {
        $this->messages[] = [$topicName, $data];
        return null;
    }
}

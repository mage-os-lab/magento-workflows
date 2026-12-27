<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Stub;

use MageOS\Workflows\Model\Queue\RetryLater;

class RecordingRetryLater extends RetryLater
{
    /** @var array<int, string> execution ID => error */
    public array $errors = [];

    public function __construct()
    {
    }

    public function handle(int $executionId, \Throwable $error): void
    {
        $this->errors[$executionId] = $error->getMessage();
    }
}

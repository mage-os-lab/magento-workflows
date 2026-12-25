<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Connection;

/**
 * What a service answered
 */
class ServiceAnswer
{
    /**
     * @param array<string, mixed> $data decoded JSON, empty when it was something else
     */
    public function __construct(
        public readonly int $status,
        public readonly array $data = []
    ) {
    }
}

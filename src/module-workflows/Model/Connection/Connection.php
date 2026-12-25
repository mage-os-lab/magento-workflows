<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Connection;

/**
 * A stored key or account, without its value.
 */
class Connection
{
    /** A plain password or key, used as {{ secrets.<name> }} */
    public const TYPE_KEY = '';

    /**
     * @param array<string, string> $details see ConnectionTypeInterface::check()
     */
    public function __construct(
        public readonly string $name,
        public readonly string $type = self::TYPE_KEY,
        public readonly array $details = [],
        public readonly string $updatedAt = ''
    ) {
    }
}

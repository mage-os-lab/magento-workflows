<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Stub;

use Magento\Framework\Exception\LocalizedException;
use MageOS\Workflows\Api\ConnectionTypeInterface;

/**
 * A service that only accepts values starting with "good"
 */
class StubConnectionType implements ConnectionTypeInterface
{
    public function getLabel(): string
    {
        return 'Chat';
    }

    public function getDescription(): string
    {
        return 'Sends messages.';
    }

    public function getValueLabel(): string
    {
        return 'Token';
    }

    public function isFile(): bool
    {
        return false;
    }

    public function getInstructions(): array
    {
        return [];
    }

    public function check(string $value): array
    {
        if (!str_starts_with($value, 'good')) {
            throw new LocalizedException(__('Chat does not know this token.'));
        }
        return ['team' => str_ends_with($value, 'beta') ? 'Beta' : 'Acme'];
    }

    public function describe(array $details): string
    {
        return $details['team'] ?? '';
    }
}

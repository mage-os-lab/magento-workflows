<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Api;

use Magento\Framework\Exception\LocalizedException;

/**
 * Implemented by an option source whose records the merchant can create while choosing one, for
 * example a discount. Ask only for what can't be guessed, everything else can be changed later in
 * the admin.
 *
 * @api
 */
interface CreatesOptionInterface
{
    /**
     * "Create a discount"
     */
    public function getCreateLabel(): string;

    /**
     * @return array<int, array<string, mixed>> fields like those of ActionMetadataInterface::getConfigForm()
     */
    public function getCreateForm(): array;

    /**
     * The permission for creating such a record in the admin
     */
    public function getCreateResource(): string;

    /**
     * @param array<string, string> $values
     * @return array{value: string, label: string} the new option
     * @throws LocalizedException when a value doesn't fit. The merchant sees the message.
     */
    public function create(array $values): array;
}

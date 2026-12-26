<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Api;

/**
 * A service that workflows can use with an account of the merchant, such as
 * Slack. Register implementations into Model\Connection\ConnectionTypePool.
 *
 * A step says which connection it uses with a config form field that carries
 * 'connection' => '<code of the type>'. The value of the field is the name of
 * the connection, optionally followed by "/" and whatever the step needs.
 *
 * @api
 */
interface ConnectionTypeInterface
{
    public function getLabel(): string;

    /**
     * One sentence that says what the connection is good for
     */
    public function getDescription(): string;

    /**
     * What the merchant pastes, for example "Bot token"
     */
    public function getValueLabel(): string;

    /**
     * True when the value is the content of a file
     */
    public function isFile(): bool;

    /**
     * How to get the value, one entry per step. Optionally add a link or a public value to copy.
     * Only include information that can be shown to everyone who manages connections.
     *
     * @return array<int, array{text: string, link?: string, url?: string, copy?: string}>
     */
    public function getInstructions(): array;

    /**
     * Ask the service whether the value works
     *
     * @return array<string, string> what the merchant may see about the account, stored as plain text
     * @throws \Magento\Framework\Exception\LocalizedException says what to do
     */
    public function check(string $value): array;

    /**
     * What to show about a connected account
     *
     * @param array<string, string> $details as returned by check()
     */
    public function describe(array $details): string;
}

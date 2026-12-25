<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Connection;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use MageOS\Workflows\Api\ConnectionTypeInterface;
use MageOS\Workflows\Model\Secrets\SecretKeyValidator;

/**
 * Connect, replace and test. Nothing is stored that the service refuses.
 */
class ConnectionManager
{
    private const MAX_NAME_LENGTH = 128;
    private const MAX_VALUE_BYTES = 40000;

    public function __construct(
        private readonly ConnectionStore $connectionStore,
        private readonly ConnectionTypePool $types,
        private readonly SecretKeyValidator $keyValidator
    ) {
    }

    /**
     * @return string the name it is stored under
     * @throws LocalizedException
     */
    public function connect(string $name, string $type, string $value): string
    {
        // People write "ERP token", steps need ERP_token
        $name = trim((string) preg_replace('/[^\w.\-]+/', '_', trim($name)), '_.');
        if (!$this->keyValidator->isValid($name) || strlen($name) > self::MAX_NAME_LENGTH) {
            throw new LocalizedException(__('Use only letters, numbers, "_" and "-" for the name.'));
        }
        if ($this->connectionStore->get($name) !== null) {
            throw new LocalizedException(__('There is already one with this name. Choose another name.'));
        }
        $this->store($name, $type, $value);

        return $name;
    }

    /**
     * @return string empty, or what to know about the account when it is another one than before
     * @throws LocalizedException
     */
    public function replace(string $name, string $value): string
    {
        $old = $this->get($name);
        $this->store($old->name, $old->type, $value);
        $details = $this->get($name)->details;

        return $details === $old->details ? '' : (string) $this->types->get($old->type)?->describe($details);
    }

    /**
     * @return ConnectionTypeInterface the service that answered
     * @throws LocalizedException
     */
    public function test(string $name): ConnectionTypeInterface
    {
        $connection = $this->get($name);
        $service = $this->types->get($connection->type);
        if ($service === null) {
            throw new LocalizedException(__('A password or key can only be tested by the step that uses it.'));
        }
        $service->check((string) $this->connectionStore->getValue($connection->name, $connection->type));

        return $service;
    }

    /**
     * @throws NoSuchEntityException
     */
    public function get(string $name): Connection
    {
        return $this->connectionStore->get($name)
            ?? throw new NoSuchEntityException(__('This connection was removed. Please reload the page.'));
    }

    /**
     * @throws LocalizedException
     */
    private function store(string $name, string $type, string $value): void
    {
        $service = $this->types->get($type);
        if ($service === null && $type !== Connection::TYPE_KEY) {
            throw new LocalizedException(__('This shop has no module for this kind of connection.'));
        }
        $value = trim($value);
        if ($value === '') {
            throw new LocalizedException(__('"%1" is empty.', $service?->getValueLabel() ?? __('Password or key')));
        }
        if (strlen($value) > self::MAX_VALUE_BYTES) {
            throw new LocalizedException(__('This is too long for a password or key.'));
        }
        $this->connectionStore->save($name, $type, $value, $service?->check($value) ?? []);
    }
}

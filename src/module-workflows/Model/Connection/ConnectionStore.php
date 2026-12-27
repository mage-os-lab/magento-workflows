<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Connection;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Encryption\EncryptorInterface;
use MageOS\Workflows\Model\Secrets\SecretMask;

/**
 * Keys and accounts in mageos_workflow_secret, values encrypted.
 *
 * Accounts of a service are only for its own steps: SecretsProviderInterface
 * doesn't know them, so {{ secrets.* }} can't send them anywhere else.
 */
class ConnectionStore
{
    public const TABLE = 'mageos_workflow_secret';

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly EncryptorInterface $encryptor,
        private readonly SecretMask $secretMask
    ) {
    }

    /**
     * The gallery and Mago only need to know whether a service has a saved account.
     */
    public function hasType(string $type): bool
    {
        $connection = $this->resourceConnection->getConnection();
        $select = $connection->select()
            ->from($this->getTable(), ['secret_id'])
            ->where('type = ?', $type)
            ->limit(1);

        return $connection->fetchOne($select) !== false;
    }

    /**
     * @param string|null $type null for all
     * @return Connection[] by name
     */
    public function getList(?string $type = null): array
    {
        $select = $this->resourceConnection->getConnection()->select()
            ->from($this->getTable(), ['key', 'type', 'details', 'updated_at'])
            ->order('key ASC');
        if ($type !== null) {
            $select->where('type = ?', $type);
        }
        $connections = [];
        foreach ($this->resourceConnection->getConnection()->fetchAll($select) as $row) {
            $connections[(string) $row['key']] = new Connection(
                (string) $row['key'],
                (string) $row['type'],
                array_map('strval', array_filter((array) json_decode((string) $row['details'], true), 'is_scalar')),
                (string) $row['updated_at']
            );
        }
        return $connections;
    }

    /**
     * Names are unique whatever the type, and MySQL doesn't tell "Slack" from "slack"
     */
    public function get(string $name): ?Connection
    {
        foreach ($this->getList() as $connection) {
            if (mb_strtolower($connection->name) === mb_strtolower($name)) {
                return $connection;
            }
        }
        return null;
    }

    /**
     * The decrypted value. Never show or log it.
     */
    public function getValue(string $name, string $type): ?string
    {
        $connection = $this->resourceConnection->getConnection();
        $value = $connection->fetchOne(
            $connection->select()
                ->from($this->getTable(), ['value'])
                ->where($connection->quoteIdentifier('key') . ' = ?', $name)
                ->where('type = ?', $type)
        );

        if ($value === false || $value === null) {
            return null;
        }
        $value = $this->encryptor->decrypt((string) $value);
        $this->secretMask->remember($name, $value);

        return $value;
    }

    /**
     * @param array<string, string> $details
     */
    public function save(string $name, string $type, string $value, array $details = []): void
    {
        $this->secretMask->remember($name, $value);
        $this->resourceConnection->getConnection()->insertOnDuplicate(
            $this->getTable(),
            [
                'key' => $name,
                'type' => $type,
                'value' => $this->encryptor->encrypt($value),
                'details' => $details === [] ? null : json_encode($details, JSON_UNESCAPED_UNICODE),
            ],
            ['type', 'value', 'details']
        );
    }

    public function delete(string $name): void
    {
        $connection = $this->resourceConnection->getConnection();
        $connection->delete($this->getTable(), [$connection->quoteIdentifier('key') . ' = ?' => $name]);
    }

    /**
     * The name in the setting of a step, see ConnectionTypeInterface
     */
    public static function nameIn(string $setting): string
    {
        return explode('/', $setting, 2)[0];
    }

    private function getTable(): string
    {
        return $this->resourceConnection->getTableName(self::TABLE);
    }
}

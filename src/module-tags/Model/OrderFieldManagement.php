<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Filter\TranslitUrl;
use MageOS\Tags\Api\Data\OrderFieldInterface;
use MageOS\Tags\Api\OrderFieldManagementInterface;

class OrderFieldManagement implements OrderFieldManagementInterface
{
    public const MAX_NAME_LENGTH = 60;
    public const MAX_VALUE_LENGTH = 10000;
    public const MAX_FIELDS = 50;

    private const TABLE = 'mageos_order_field';
    private const MAX_SUGGESTIONS = 100;

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly TranslitUrl $translitUrl
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getList(int $orderId): array
    {
        $connection = $this->resourceConnection->getConnection();
        $rows = $connection->fetchAll(
            $connection->select()
                ->from($this->getTable(self::TABLE), ['code', 'name', 'value'])
                ->where('order_id = ?', $orderId)
                ->order('name')
        );
        if ($rows === []) {
            $this->checkOrder($orderId);
        }
        return array_map(
            static fn (array $row): OrderField => new OrderField(
                (string) $row['code'],
                (string) $row['name'],
                (string) $row['value']
            ),
            $rows
        );
    }

    /**
     * @inheritDoc
     */
    public function set(int $orderId, string $name, string $value): OrderFieldInterface
    {
        $name = trim((string) preg_replace('/\s+/u', ' ', $name));
        $code = $this->getCode($name);
        $value = trim($value);
        if ($value === '') {
            throw new LocalizedException(__('Enter a value for "%1".', $name));
        }
        if (mb_strlen($value) > self::MAX_VALUE_LENGTH) {
            throw new LocalizedException(
                __('The value of "%1" is too long. Up to %2 characters are possible.', $name, self::MAX_VALUE_LENGTH)
            );
        }
        $fields = [];
        foreach ($this->getList($orderId) as $field) {
            $fields[$field->getCode()] = $field;
        }
        if (!isset($fields[$code]) && count($fields) >= self::MAX_FIELDS) {
            throw new LocalizedException(
                __('An order can have up to %1 custom fields. Remove one first.', self::MAX_FIELDS)
            );
        }
        // The name stays as it was first written
        $this->resourceConnection->getConnection()->insertOnDuplicate(
            $this->getTable(self::TABLE),
            ['order_id' => $orderId, 'code' => $code, 'name' => $name, 'value' => $value],
            ['value']
        );
        return new OrderField($code, isset($fields[$code]) ? $fields[$code]->getName() : $name, $value);
    }

    /**
     * @inheritDoc
     */
    public function remove(int $orderId, string $name): bool
    {
        $code = $this->getCode($name);
        $removed = $this->resourceConnection->getConnection()->delete(
            $this->getTable(self::TABLE),
            ['order_id = ?' => $orderId, 'code = ?' => $code]
        );
        if ($removed === 0) {
            $this->checkOrder($orderId);
        }
        return $removed > 0;
    }

    /**
     * The code for a name: "Gift message" is "gift_message"
     *
     * @throws LocalizedException
     */
    public function getCode(string $name): string
    {
        $name = trim($name);
        if ($name === '') {
            throw new LocalizedException(__('Enter a name for the field.'));
        }
        if (mb_strlen($name) > self::MAX_NAME_LENGTH) {
            throw new LocalizedException(
                __('The name of a field can have up to %1 characters.', self::MAX_NAME_LENGTH)
            );
        }
        $code = substr(str_replace('-', '_', $this->translitUrl->filter($name)), 0, 64);
        if ($code === '') {
            throw new LocalizedException(
                __('"%1" can\'t be the name of a field. Use at least one letter from A to Z or a number.', $name)
            );
        }
        return $code;
    }

    /**
     * Names that other orders use
     *
     * @return array<string, string> code => name
     */
    public function getKnownNames(): array
    {
        $connection = $this->resourceConnection->getConnection();

        return array_map('strval', $connection->fetchPairs(
            $connection->select()
                ->from($this->getTable(self::TABLE), ['code', 'name' => new \Zend_Db_Expr('MIN(name)')])
                ->group('code')
                ->limit(self::MAX_SUGGESTIONS)
        ));
    }

    /**
     * @throws NoSuchEntityException
     */
    private function checkOrder(int $orderId): void
    {
        $connection = $this->resourceConnection->getConnection();
        $select = $connection->select()
            ->from($this->getTable(RecordType::Order->getRecordTable()), ['entity_id'])
            ->where('entity_id = ?', $orderId);
        if (!$connection->fetchOne($select)) {
            throw new NoSuchEntityException(RecordType::Order->describeMissing($orderId));
        }
    }

    private function getTable(string $name): string
    {
        return $this->resourceConnection->getTableName($name);
    }
}

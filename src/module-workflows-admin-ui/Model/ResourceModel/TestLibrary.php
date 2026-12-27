<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Model\ResourceModel;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\LocalizedException;

/**
 * The library belongs to one admin in one workflow. Only an explicit save or
 * delete mutates it. No queries on the event or execution paths.
 */
class TestLibrary
{
    private const TABLE = 'mageos_workflow_test_case';
    private const LIMIT = 12;

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly EncryptorInterface $encryptor
    ) {
    }

    /**
     * @return array<int, array<string, mixed>> keep even unreadable entries removable after a key rotation
     */
    public function all(int $userId, int $workflowId): array
    {
        $db = $this->resource->getConnection();
        $rows = $db->fetchPairs($db->select()
            ->from($this->resource->getTableName(self::TABLE), ['test_id', 'test_input'])
            ->where('user_id = ?', $userId)
            ->where('workflow_id = ?', $workflowId)
            ->order('test_id DESC')
            ->limit(self::LIMIT));
        $items = [];
        foreach ($rows as $id => $text) {
            try {
                $data = json_decode($this->encryptor->decrypt($text), true, 12, JSON_THROW_ON_ERROR);
                $items[(int) $id] = is_array($data) ? $data : [];
            } catch (\Exception) {
                $items[(int) $id] = [];
            }
        }
        return $items;
    }

    /**
     * Serialize inserts per workflow so two tabs cannot exceed the limit.
     *
     * @param array<string, mixed> $input
     * @throws LocalizedException
     */
    public function save(int $userId, int $workflowId, int $id, array $input): int
    {
        /** @var \Magento\Framework\DB\Adapter\Pdo\Mysql $db */
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);
        $encrypted = $this->encryptor->encrypt(json_encode($input, JSON_THROW_ON_ERROR));
        $db->beginTransaction();
        try {
            $db->fetchOne($db->select()
                ->from($this->resource->getTableName('mageos_workflow'), ['workflow_id'])
                ->where('workflow_id = ?', $workflowId)
                ->forUpdate(true));
            $ids = $db->fetchCol($db->select()->from($table, ['test_id'])
                ->where('user_id = ?', $userId)
                ->where('workflow_id = ?', $workflowId)
                ->forUpdate(true));
            if ($id > 0) {
                if (!in_array($id, array_map('intval', $ids), true)) {
                    throw new LocalizedException(__('This test is no longer available.'));
                }
                $db->update($table, ['test_input' => $encrypted], [
                    'test_id = ?' => $id,
                    'user_id = ?' => $userId,
                    'workflow_id = ?' => $workflowId,
                ]);
            } else {
                if (count($ids) >= self::LIMIT) {
                    throw new LocalizedException(__('You can save %1 tests here. Delete one first.', self::LIMIT));
                }
                $db->insert($table, [
                    'user_id' => $userId,
                    'workflow_id' => $workflowId,
                    'test_input' => $encrypted,
                ]);
                $id = (int) $db->lastInsertId($table);
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        return $id;
    }

    /**
     * Deleting the underlying record must not prevent removing a test.
     */
    public function delete(int $userId, int $workflowId, int $id): void
    {
        $this->resource->getConnection()->delete($this->resource->getTableName(self::TABLE), [
            'user_id = ?' => $userId,
            'workflow_id = ?' => $workflowId,
            'test_id = ?' => $id,
        ]);
    }
}

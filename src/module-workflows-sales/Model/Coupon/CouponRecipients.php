<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Model\Coupon;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\Encryption\EncryptorInterface;

/**
 * Who already got a coupon code from a workflow. Only a hash is stored, so this isn't a list of email addresses,
 * and it stays when a customer is anonymized.
 */
class CouponRecipients
{
    private const TABLE = 'mageos_workflow_coupon_recipient';

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly EncryptorInterface $encryptor
    ) {
    }

    /**
     * Ask before creating the code: of two runs at the same time only one gets it
     *
     * @param string $step the step, its run and the item of its loop, see ExecutionContextInterface::getDedupeKey()
     * @return bool false for somebody who already got one, unless it was the same step that tries again
     */
    public function claim(int $workflowId, string $step, string $person): bool
    {
        /** @var Mysql $connection */
        $connection = $this->resourceConnection->getConnection();
        $connection->insertArray(
            $this->resourceConnection->getTableName(self::TABLE),
            ['workflow_id', 'recipient', 'run'],
            [[$workflowId, $this->hash($person), sha1($step)]],
            AdapterInterface::INSERT_IGNORE
        );
        return !$this->has($workflowId, $step, $person);
    }

    /**
     * There was no code after all
     */
    public function release(int $workflowId, string $step, string $person): void
    {
        $this->resourceConnection->getConnection()->delete(
            $this->resourceConnection->getTableName(self::TABLE),
            [
                'workflow_id = ?' => $workflowId,
                'recipient = ?' => $this->hash($person),
                'run = ?' => sha1($step),
            ]
        );
    }

    /**
     * Whether somebody got a code from another step, run or item
     */
    public function has(int $workflowId, string $step, string $person): bool
    {
        $connection = $this->resourceConnection->getConnection();

        return (bool) $connection->fetchOne(
            $connection->select()
                ->from($this->resourceConnection->getTableName(self::TABLE), ['recipient'])
                ->where('workflow_id = ?', $workflowId)
                ->where('recipient = ?', $this->hash($person))
                ->where('run <> ?', sha1($step))
        );
    }

    private function hash(string $person): string
    {
        return $this->encryptor->hash(mb_strtolower(trim($person)));
    }
}

<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Action;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;

/**
 * What all workflows together may use up on one day, such as requests to an AI
 * or the value of gift cards. A mistake in a loop would get expensive without it.
 */
class DailyLimit
{
    private const TABLE = 'mageos_workflow_daily_use';

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly TimezoneInterface $timezone
    ) {
    }

    /**
     * Take a part of today's limit. In a transaction, a rollback gives it back.
     *
     * @param string $code what the limit is for, up to 32 characters
     * @return bool false when that would be too much, then nothing is taken
     */
    public function take(string $code, float $amount, float $limit): bool
    {
        if ($amount > $limit) {
            return false;
        }
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName(self::TABLE);
        $row = ['code' => $code, 'day' => $this->timezone->date()->format('Y-m-d')];
        // Locks the row until the transaction ends, so nobody else takes the same part
        $connection->insertOnDuplicate($table, $row, ['code']);

        return $connection->update(
            $table,
            ['used' => new Expression($connection->quoteInto('used + ?', sprintf('%.4F', $amount)))],
            [
                'code = ?' => $row['code'],
                'day = ?' => $row['day'],
                'used <= ?' => sprintf('%.4F', $limit - $amount),
            ]
        ) > 0;
    }
}

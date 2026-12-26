<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminExtension\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Data\OptionSourceInterface;
use MageOS\Workflows\Model\Lookup\EntityLookupPool;
use MageOS\Workflows\Model\Suppression\PauseSwitch;

/**
 * The orders that came in while all workflows were paused
 */
class MissedOrders implements OptionSourceInterface
{
    /** Name of the filter in the list of orders. Its value is the beginning of the pause, in seconds. */
    public const FILTER = 'mageos_workflows_pause';

    private const CONNECTION = 'sales';

    public function __construct(
        private readonly PauseSwitch $pauseSwitch,
        private readonly EntityLookupPool $lookupPool,
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * @param array{from: string, to: string|null, by: string|null} $pause
     */
    public function count(array $pause): int
    {
        // The package that registers orders needs the module with the table
        if (!$this->lookupPool->has('sales_order')) {
            return 0;
        }
        $connection = $this->resourceConnection->getConnection(self::CONNECTION);
        $select = $connection->select()
            ->from($this->resourceConnection->getTableName('sales_order', self::CONNECTION), ['COUNT(*)']);
        foreach (self::getCondition($pause) as $operator => $time) {
            $select->where('created_at ' . ($operator === 'gteq' ? '>=' : '<') . ' ?', $time);
        }
        return (int) $connection->fetchOne($select);
    }

    /**
     * Pauses to choose from, newest first
     *
     * @return array<int, array{value: int, label: string}>
     */
    public function toOptionArray(): array
    {
        return array_map(fn (array $pause): array => [
            'value' => self::getKey($pause),
            'label' => $pause['to'] === null
                ? (string) __('Since %1', $this->pauseSwitch->formatTime($pause['from']))
                : (string) __(
                    '%1 to %2',
                    $this->pauseSwitch->formatTime($pause['from']),
                    $this->pauseSwitch->formatTime($pause['to'])
                ),
        ], $this->pauseSwitch->getPauses());
    }

    /**
     * What created_at has to be, for a value of the filter
     *
     * @return array{gteq: string, lt?: string}|null null when nobody knows this pause any more
     */
    public function getFilterCondition(int $key): ?array
    {
        foreach ($this->pauseSwitch->getPauses() as $pause) {
            if (self::getKey($pause) === $key) {
                return self::getCondition($pause);
            }
        }
        return null;
    }

    /**
     * @param array{from: string, to: string|null, by: string|null} $pause
     */
    public static function getKey(array $pause): int
    {
        return (int) strtotime($pause['from']);
    }

    /**
     * @param array{from: string, to: string|null, by: string|null} $pause
     * @return array{gteq: string, lt?: string}
     */
    private static function getCondition(array $pause): array
    {
        return array_map(
            static fn (string $time): string => gmdate('Y-m-d H:i:s', (int) strtotime($time)),
            array_filter(['gteq' => $pause['from'], 'lt' => $pause['to']])
        );
    }
}

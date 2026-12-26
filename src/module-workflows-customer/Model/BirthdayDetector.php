<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use MageOS\WorkflowsTriggersCore\Service\EventPublisher;
use Psr\Log\LoggerInterface;

/**
 * Publishes customer.birthday_upcoming for customers whose birthday is a number of
 * days away. Each workflow can ask for another number, see TriggerSettings.
 *
 * "Today" is the date in the time zone of the default configuration, also for
 * websites with another one. February 29 counts as February 28 in other years.
 *
 * mageos_workflow_birthday_flag remembers who had the event for which year and
 * number. If publishing fails, nothing is remembered and the next run tries again.
 */
class BirthdayDetector
{
    private const BATCH_SIZE = 500;

    private const CUSTOMER_TABLE = 'customer_entity';
    private const FLAG_TABLE = 'mageos_workflow_birthday_flag';
    private const EVENT_NAME = 'customer.birthday_upcoming';

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly TimezoneInterface $timezone,
        private readonly EventPublisher $eventPublisher,
        private readonly BirthdayCalculator $birthdayCalculator,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): void
    {
        foreach ($this->eventPublisher->getWantedNumbers(self::EVENT_NAME) as $daysAhead) {
            $this->announceAll($daysAhead);
        }
    }

    private function announceAll(int $daysAhead): void
    {
        $today = new \DateTimeImmutable('now', $this->configuredTimezone());
        $target = $today->modify(sprintf('+%d days', $daysAhead));
        $targetYear = (int) $target->format('Y');
        $monthDays = $this->birthdayCalculator->anniversaryMonthDaysFor($target);

        $connection = $this->resourceConnection->getConnection();
        $flaggedAt = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');

        do {
            $customers = $this->fetchCandidates($connection, $monthDays, $targetYear, $daysAhead);
            $flagged = $this->announce($connection, $customers, $daysAhead, $targetYear, $flaggedAt);
            // The job runs once a day, so a full batch isn't the end
        } while ($flagged > 0 && count($customers) === self::BATCH_SIZE);
    }

    /**
     * @param array<int, array<string, mixed>> $customers
     * @return int how many were published and flagged
     */
    private function announce(
        AdapterInterface $connection,
        array $customers,
        int $daysAhead,
        int $targetYear,
        string $flaggedAt
    ): int {
        $flagTable = $this->resourceConnection->getTableName(self::FLAG_TABLE);
        $flagged = 0;
        foreach ($customers as $customer) {
            $customerId = (int) $customer['entity_id'];
            try {
                $this->publish($customerId, $customer, $daysAhead);
            } catch (\Throwable $e) {
                $this->logger->error(sprintf(
                    'BirthdayDetector: failed publishing "%s" for customer #%d: %s',
                    self::EVENT_NAME,
                    $customerId,
                    $e->getMessage()
                ), ['exception' => $e]);
                // Do not flag - retry on the next run.
                continue;
            }
            $this->flag($connection, $flagTable, $customerId, $targetYear, $daysAhead, $flaggedAt);
            $flagged++;
        }
        return $flagged;
    }

    private function configuredTimezone(): \DateTimeZone
    {
        try {
            return new \DateTimeZone($this->timezone->getConfigTimezone());
        } catch (\Throwable $e) {
            $this->logger->debug(
                'BirthdayDetector: falling back to UTC (' . $e->getMessage() . ')'
            );
            return new \DateTimeZone('UTC');
        }
    }

    /**
     * @param string[] $monthDays
     * @return array<int, array<string, mixed>>
     */
    private function fetchCandidates(
        AdapterInterface $connection,
        array $monthDays,
        int $targetYear,
        int $daysAhead
    ): array {
        $customerTable = $this->resourceConnection->getTableName(self::CUSTOMER_TABLE);
        $flagTable = $this->resourceConnection->getTableName(self::FLAG_TABLE);

        $select = $connection->select()
            ->from(['c' => $customerTable], ['entity_id', 'dob', 'store_id', 'website_id'])
            ->joinLeft(
                ['f' => $flagTable],
                sprintf(
                    'f.customer_id = c.entity_id AND f.birth_year = %d AND f.days_ahead = %d',
                    $targetYear,
                    $daysAhead
                ),
                []
            )
            ->where('c.dob IS NOT NULL')
            ->where("DATE_FORMAT(c.dob, '%m-%d') IN (?)", $monthDays)
            ->where('f.customer_id IS NULL')
            ->limit(self::BATCH_SIZE);

        return $connection->fetchAll($select);
    }

    /**
     * @param array<string, mixed> $customer
     */
    private function publish(int $customerId, array $customer, int $daysAhead): void
    {
        $this->eventPublisher->publish(self::EVENT_NAME, [
            // 'customerId' hydrates via CustomerRepositoryInterface::getById($customerId).
            'customerId' => $customerId,
            'entity_id' => $customerId,
            'dob' => $customer['dob'] ?? null,
            'days_until_birthday' => $daysAhead,
            'store_id' => (int) ($customer['store_id'] ?? 0),
            'website_id' => (int) ($customer['website_id'] ?? 0),
        ]);
    }

    private function flag(
        AdapterInterface $connection,
        string $flagTable,
        int $customerId,
        int $birthYear,
        int $daysAhead,
        string $flaggedAt
    ): void {
        $connection->insertOnDuplicate(
            $flagTable,
            [
                'customer_id' => $customerId,
                'birth_year' => $birthYear,
                'days_ahead' => $daysAhead,
                'flagged_at' => $flaggedAt,
            ],
            ['flagged_at']
        );
    }
}

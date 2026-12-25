<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Model\Rule\Hydrator;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use MageOS\Workflows\Model\Rule\AggregateProviderInterface;
use MageOS\WorkflowsCustomer\Model\BirthdayCalculator;

/**
 * Conditions on the birthday of a customer: birthday_month, and
 * days_until_birthday, which is 0 on the day itself. "Today" is the date in the
 * time zone of the shop, like for BirthdayDetector.
 *
 * Without a date of birth both are missing, and only "is not" matches.
 */
class CustomerBirthdayAggregateProvider implements AggregateProviderInterface
{
    /**
     * Attribute code => [label, workflow input type]. Labels are raw strings
     * (__()-wrapped by the consuming condition root).
     */
    private const ATTRIBUTE_METADATA = [
        'days_until_birthday' => ['label' => 'Days Until Birthday', 'input_type' => 'numeric'],
        'birthday_month' => ['label' => 'Birthday Month', 'input_type' => 'select'],
    ];

    private const CUSTOMER_TABLE = 'customer_entity';

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly BirthdayCalculator $birthdayCalculator,
        private readonly TimezoneInterface $timezone
    ) {
    }

    /**
     * @return array<string, array{label: string, input_type: string}>
     */
    public function getAttributeMetadata(): array
    {
        $metadata = self::ATTRIBUTE_METADATA;
        $metadata['birthday_month']['options'] = static function (): array {
            $months = [];
            for ($month = 1; $month <= 12; $month++) {
                $months[$month] = __(date('F', (int) mktime(0, 0, 0, $month, 1, 2026)));
            }
            return $months;
        };
        return $metadata;
    }

    /**
     * @return array{days_until_birthday?: int, birthday_month?: int}
     */
    public function getAggregates(int $entityId): array
    {
        $dob = $this->fetchDob($entityId);
        if ($dob === null) {
            // No date of birth: both attributes absent (fail-toward-false).
            return [];
        }

        $today = new \DateTimeImmutable('now', new \DateTimeZone($this->timezone->getConfigTimezone()));
        return [
            'days_until_birthday' => $this->birthdayCalculator->daysUntilNextBirthday($dob, $today),
            'birthday_month' => $this->birthdayCalculator->birthdayMonth($dob),
        ];
    }

    private function fetchDob(int $entityId): ?\DateTimeImmutable
    {
        $connection = $this->resourceConnection->getConnection();
        $select = $connection->select()
            ->from($this->resourceConnection->getTableName(self::CUSTOMER_TABLE), ['dob'])
            ->where('entity_id = ?', $entityId)
            ->limit(1);

        $dobRaw = $connection->fetchOne($select);
        if (!is_string($dobRaw) || trim($dobRaw) === '') {
            return null;
        }

        try {
            return new \DateTimeImmutable($dobRaw, new \DateTimeZone('UTC'));
        } catch (\Throwable $e) {
            return null;
        }
    }
}

<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsB2b\Model;

use Magento\Framework\Api\SimpleDataObjectConverter;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use MageOS\B2BCompany\Api\Data\CompanyInterface;
use MageOS\B2BCompany\Model\Company;
use MageOS\Workflows\Model\Search\Field;

/**
 * The fields of a company that steps can change: a few of its own, and
 * everything another module added to its table.
 */
class CompanyFields
{
    /** Set by the module, or changed by an own step */
    private const FIXED = ['entity_id', 'status', 'website_id', 'main_member_id', 'created_at', 'updated_at'];

    /** Whole numbers and their size in bits */
    private const INTEGERS = ['tinyint' => 8, 'smallint' => 16, 'mediumint' => 24, 'int' => 32, 'bigint' => 64];

    private const DECIMALS = ['decimal', 'float', 'double'];

    private const DATES = ['date', 'datetime', 'timestamp'];

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly CompanyOptions $options
    ) {
    }

    /**
     * @return array<string, string> code => label
     */
    public function getFields(): array
    {
        return $this->getOwnFields() + $this->getExtraFields();
    }

    /**
     * @return array<string, string> code => label
     */
    public function getExtraFields(): array
    {
        $extra = array_diff(array_keys($this->getColumns()), self::FIXED, array_keys($this->getOwnFields()));

        return array_combine($extra, array_map(
            static fn (string $code): string => (string) __(ucwords(str_replace('_', ' ', $code))),
            $extra
        ));
    }

    private function isNumber(string $code): bool
    {
        $type = $this->getColumns()[$code]['DATA_TYPE'] ?? '';

        return isset(self::INTEGERS[$type]) || in_array($type, self::DECIMALS, true);
    }

    /**
     * The fields other modules added, for "Get Companies"
     *
     * @return array<string, Field>
     */
    public function getExtraSearchFields(): array
    {
        $fields = [];
        foreach ($this->getExtraFields() as $code => $label) {
            $type = $this->getColumns()[$code]['DATA_TYPE'] ?? '';
            $fields[$code] = match (true) {
                $this->isNumber($code) => Field::number($label, 'main.' . $code),
                $type === 'date' => Field::day($label, 'main.' . $code),
                in_array($type, self::DATES, true) => Field::date($label, 'main.' . $code),
                default => Field::text($label, 'main.' . $code),
            };
        }
        return $fields;
    }

    /**
     * @throws LocalizedException when the field can't hold the value
     */
    public function set(CompanyInterface $company, string $code, ?string $value): void
    {
        $label = $this->getFields()[$code]
            ?? throw new LocalizedException(__('A company has no field "%1".', $code));
        if ($value === null) {
            if ($code === CompanyInterface::NAME || !($this->getColumns()[$code]['NULLABLE'] ?? true)) {
                throw new LocalizedException(__('"%1" can\'t be empty.', $label));
            }
        } else {
            $this->check($code, $label, $value);
        }
        /** @var Company $company */
        $company->setData($code, $value);

        // A module that added the field may prefer its extension attribute when saving
        $setter = 'set' . SimpleDataObjectConverter::snakeCaseToUpperCamelCase($code);
        $extension = $company->getExtensionAttributes();
        if ($extension !== null && method_exists($extension, $setter)) {
            $extension->$setter($value);
        }
    }

    /**
     * What a value looks like to a merchant: the name of a customer group, not its ID
     */
    public function format(string $code, mixed $value): string
    {
        $value = (string) $value;
        if ($code !== CompanyInterface::CUSTOMER_GROUP_ID || $value === '') {
            return $value;
        }
        return array_column($this->options->getCustomerGroups(), 'label', 'value')[$value] ?? $value;
    }

    public function getMembersCountSql(): string
    {
        return '(SELECT COUNT(*) FROM ' . $this->resourceConnection->getTableName('company_member')
            . ' AS members WHERE members.company_id = main.entity_id AND members.status = 2)';
    }

    /**
     * @throws LocalizedException
     */
    private function check(string $code, string $label, string $value): void
    {
        $column = $this->getColumns()[$code] ?? [];
        $maxLength = (int) ($column['LENGTH'] ?? 0);
        if ($code === CompanyInterface::CUSTOMER_GROUP_ID) {
            $isValid = in_array($value, array_column($this->options->getCustomerGroups(), 'value'), true);
        } elseif ($code === CompanyInterface::EMAIL) {
            $isValid = filter_var($value, FILTER_VALIDATE_EMAIL) !== false;
        } else {
            $isValid = $this->isValueOf($column, $value);
        }
        if (!$isValid) {
            throw new LocalizedException(__('"%1" doesn\'t fit into the field "%2".', $value, $label));
        }
        if ($maxLength > 0 && !$this->isNumber($code) && mb_strlen($value) > $maxLength) {
            throw new LocalizedException(
                __('The text for "%1" is too long. It can have %2 characters.', $label, $maxLength)
            );
        }
    }

    /**
     * Magento lets the database change what doesn't fit: 70000 would become 65535 without an error
     *
     * @param array<string, mixed> $column
     */
    private function isValueOf(array $column, string $value): bool
    {
        $type = $column['DATA_TYPE'] ?? '';
        if (in_array($type, self::DATES, true)) {
            return strtotime($value) !== false;
        }
        if (isset(self::INTEGERS[$type])) {
            $isUnsigned = !empty($column['UNSIGNED']);
            $limit = 2 ** (self::INTEGERS[$type] - ($isUnsigned ? 0 : 1));

            return is_numeric($value) && floor((float) $value) === (float) $value
                && $value >= ($isUnsigned ? 0 : -$limit) && $value < $limit;
        }
        if (in_array($type, self::DECIMALS, true)) {
            $digits = isset($column['PRECISION']) ? $column['PRECISION'] - (int) ($column['SCALE'] ?? 0) : null;

            return is_numeric($value) && ($digits === null || abs((float) $value) < 10 ** $digits);
        }
        return true;
    }

    /**
     * @return array<string, string>
     */
    private function getOwnFields(): array
    {
        return [
            CompanyInterface::NAME => (string) __('Company name'),
            CompanyInterface::EMAIL => (string) __('Company email'),
            CompanyInterface::PAYMENT_TERMS => (string) __('Payment terms'),
            CompanyInterface::CUSTOMER_GROUP_ID => (string) __('Customer group'),
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function getColumns(): array
    {
        $table = $this->resourceConnection->getTableName('company');

        return $this->resourceConnection->getConnection()->describeTable($table);
    }
}

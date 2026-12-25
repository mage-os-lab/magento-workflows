<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Model\Option;

use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\SalesRule\Model\ResourceModel\Rule\CollectionFactory;
use MageOS\Workflows\Api\CreatesOptionInterface;
use MageOS\Workflows\Model\Option\AbstractOptionSource;
use MageOS\WorkflowsSales\Model\Coupon\RuleCreator;

/**
 * Cart price rules that can create coupon codes
 */
class CouponRuleOptionSource extends AbstractOptionSource implements CreatesOptionInterface
{
    public function __construct(
        private readonly CollectionFactory $ruleCollectionFactory,
        private readonly RuleCreator $ruleCreator,
        private readonly TimezoneInterface $timezone
    ) {
    }

    public function getCode(): string
    {
        return 'coupon_rules';
    }

    /**
     * Rules the coupon step would refuse aren't offered. The editor still
     * finds the name of one that was chosen before.
     *
     * @inheritDoc
     */
    public function fetch(?string $query = null): array
    {
        $options = array_filter(
            $this->loadOptions(),
            static fn (array $option): bool => $option['creates_codes'] || $option['value'] === trim((string) $query)
        );
        return array_map(
            static fn (array $option): array => ['value' => $option['value'], 'label' => $option['label']],
            self::filter($options, $query, self::RESULT_LIMIT)
        );
    }

    public function getCreateLabel(): string
    {
        return (string) __('Create a discount');
    }

    public function getCreateForm(): array
    {
        return $this->ruleCreator->getForm();
    }

    public function getCreateResource(): string
    {
        return 'Magento_SalesRule::quote';
    }

    /**
     * @inheritDoc
     */
    public function create(array $values): array
    {
        return $this->ruleCreator->create($values);
    }

    /**
     * @return array<int, array{value: string, label: string, creates_codes: bool}>
     */
    protected function loadOptions(): array
    {
        $collection = $this->ruleCollectionFactory->create();
        $collection->addFieldToSelect([
            'rule_id', 'name', 'is_active', 'use_auto_generation', 'to_date', 'simple_action', 'discount_amount',
        ]);
        $today = $this->timezone->date()->format('Y-m-d');
        $options = [];
        foreach ($collection as $rule) {
            $end = substr((string) $rule->getData('to_date'), 0, 10);
            $options[] = [
                'value' => (string) $rule->getData('rule_id'),
                'label' => $this->ruleCreator->label(
                    (string) $rule->getData('name'),
                    (string) $rule->getData('simple_action'),
                    (string) $rule->getData('discount_amount')
                ),
                'creates_codes' => $rule->getData('is_active') && $rule->getData('use_auto_generation')
                    && ($end === '' || $end >= $today),
            ];
        }
        // Two workflows with a new discount of 10% each: only the number tells their rules apart
        $names = array_count_values(array_column($options, 'label'));
        foreach ($options as $key => $option) {
            if ($names[$option['label']] > 1) {
                $options[$key]['label'] = (string) __('%1 (ID %2)', $option['label'], $option['value']);
            }
        }
        return $options;
    }
}

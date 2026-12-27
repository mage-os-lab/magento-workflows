<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Model\Coupon;

use Magento\Customer\Model\ResourceModel\Group\CollectionFactory as GroupCollectionFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\SalesRule\Api\Data\RuleInterface;
use Magento\SalesRule\Api\Data\RuleInterfaceFactory;
use Magento\SalesRule\Api\RuleRepositoryInterface;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Workflows\Model\Text\ShopFormats;

/**
 * Creates a cart price rule for the coupons of a workflow, without the long form of the admin
 */
class RuleCreator
{
    private const MAX_NAME = 255;
    private const MAX_DAYS = 3650;

    public function __construct(
        private readonly RuleInterfaceFactory $ruleFactory,
        private readonly RuleRepositoryInterface $ruleRepository,
        private readonly StoreManagerInterface $storeManager,
        private readonly GroupCollectionFactory $groupCollectionFactory,
        private readonly ShopFormats $shopFormats,
        private readonly TimezoneInterface $timezone
    ) {
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getForm(): array
    {
        return [
            [
                'name' => 'amount',
                'label' => (string) __('Discount'),
                'type' => 'number',
                'required' => true,
                'min' => 0,
                'default' => '10',
            ],
            [
                'name' => 'kind',
                'label' => (string) __('Kind of discount'),
                'type' => 'select',
                'required' => true,
                'default' => RuleInterface::DISCOUNT_ACTION_BY_PERCENT,
                'options' => [
                    ['value' => RuleInterface::DISCOUNT_ACTION_BY_PERCENT, 'label' => (string) __('Percent')],
                    [
                        'value' => RuleInterface::DISCOUNT_ACTION_FIXED_AMOUNT_FOR_CART,
                        'label' => (string) __('Amount off the whole cart'),
                    ],
                ],
                'help' => (string) __(
                    'Each code works once, on all websites and for all customers. You can change this later '
                    . 'under Marketing > Cart Price Rules.'
                ),
            ],
            [
                'name' => 'name',
                'label' => (string) __('Name'),
                'type' => 'text',
                'required' => false,
                'placeholder' => (string) __('Thank you for five orders'),
                'help' => (string) __('Tells your discounts apart. Customers can see it in the cart.'),
            ],
            [
                'name' => 'days',
                'label' => (string) __('Ends after how many days?'),
                'type' => 'number',
                'required' => false,
                'min' => 1,
                'step' => 1,
                'help' => (string) __(
                    'After that, none of its codes work any more and the workflow can\'t create new ones. '
                    . 'Leave empty for no end.'
                ),
            ],
        ];
    }

    /**
     * @param array<string, string> $values
     * @return array{value: string, label: string}
     * @throws LocalizedException
     */
    public function create(array $values): array
    {
        $amount = trim($values['amount'] ?? '');
        $isPercent = ($values['kind'] ?? '') !== RuleInterface::DISCOUNT_ACTION_FIXED_AMOUNT_FOR_CART;
        if (!is_numeric($amount) || (float) $amount <= 0) {
            throw new LocalizedException(__('Enter the discount as a number, such as 10.'));
        }
        if ($isPercent && (float) $amount > 100) {
            throw new LocalizedException(__('A discount can be 100% at most.'));
        }
        $days = trim($values['days'] ?? '');
        if ($days !== '' && (!ctype_digit($days) || (int) $days < 1 || (int) $days > self::MAX_DAYS)) {
            throw new LocalizedException(__('Enter the days as a whole number, or leave the field empty.'));
        }
        $action = $isPercent
            ? RuleInterface::DISCOUNT_ACTION_BY_PERCENT
            : RuleInterface::DISCOUNT_ACTION_FIXED_AMOUNT_FOR_CART;
        $worth = $this->describe($action, $amount);
        $name = mb_substr(trim($values['name'] ?? ''), 0, self::MAX_NAME) ?: $worth;
        /** @var RuleInterface $rule */
        $rule = $this->ruleFactory->create();
        $rule->setName($name)
            ->setDescription((string) __('Created in a workflow. The workflow creates the coupon codes.'))
            ->setIsActive(true)
            ->setWebsiteIds(array_map('intval', array_keys($this->storeManager->getWebsites())))
            ->setCustomerGroupIds(array_map('intval', $this->groupCollectionFactory->create()->getAllIds()))
            ->setSimpleAction($action)
            ->setDiscountAmount((float) $amount)
            ->setDiscountStep(0)
            ->setSortOrder(0)
            ->setStopRulesProcessing(false)
            ->setCouponType(RuleInterface::COUPON_TYPE_SPECIFIC_COUPON)
            ->setUseAutoGeneration(true)
            ->setUsesPerCoupon(1)
            ->setUsesPerCustomer(0);
        if ($days !== '') {
            $rule->setToDate($this->timezone->date()->modify('+' . $days . ' days')->format('Y-m-d'));
        }

        return [
            'value' => (string) $this->ruleRepository->save($rule)->getRuleId(),
            'label' => $this->label($name, $action, $amount),
        ];
    }

    /**
     * "Birthday (15% off)", if the name doesn't say it
     */
    public function label(string $name, string $action, float|string $amount): string
    {
        $worth = $this->describe($action, $amount);
        $number = preg_quote($this->shopFormats->get(0)->formatNumber((string) (float) $amount), '/');
        $end = $action === RuleInterface::DISCOUNT_ACTION_BY_PERCENT ? '\s*%' : '(?:[.,]0+)?(?![.,]?\d)';

        return $worth === '' || preg_match('/(?<![\d.,])' . $number . $end . '/u', $name) === 1
            ? $name
            : $name . ' (' . $worth . ')';
    }

    /**
     * "15% off", empty for a discount that takes more than that to explain
     */
    private function describe(string $action, float|string $amount): string
    {
        $format = $this->shopFormats->get(0);
        $amount = (string) (float) $amount;

        return (string) match ($action) {
            RuleInterface::DISCOUNT_ACTION_BY_PERCENT => __('%1 off', $format->formatNumber($amount) . '%'),
            RuleInterface::DISCOUNT_ACTION_FIXED_AMOUNT_FOR_CART => __('%1 off', $format->formatMoney($amount, null)),
            RuleInterface::DISCOUNT_ACTION_FIXED_AMOUNT => __(
                '%1 off each product',
                $format->formatMoney($amount, null)
            ),
            default => '',
        };
    }
}

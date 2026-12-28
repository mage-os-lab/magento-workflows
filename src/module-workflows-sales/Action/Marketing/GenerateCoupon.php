<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Action\Marketing;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\SalesRule\Api\Data\RuleInterface;
use Magento\SalesRule\Api\RuleRepositoryInterface;
use Magento\SalesRule\Model\CouponGenerator;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\ConfigFieldTypesInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Api\SummarizesResultInterface;
use MageOS\Workflows\Model\Action\AbstractAction;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Model\Rule\HydrationProviderInterface;
use MageOS\WorkflowsSales\Model\Cart\CartLink;
use MageOS\WorkflowsSales\Model\Coupon\CouponRecipients;

/**
 * marketing.generate_coupon: creates one coupon code for a cart price rule.
 *
 * Later steps use it as {{ steps.<key>.coupon_code }}, for example in an email, or as the link
 * {{ steps.<key>.cart_url }}, which opens the cart and fills in the code.
 * Rules that are switched off or over are refused: nobody could redeem the code.
 */
class GenerateCoupon extends AbstractAction implements
    SimulateableActionInterface,
    DescribesOutputInterface,
    ConfigFieldTypesInterface,
    SummarizesResultInterface
{
    private const CODE_LENGTH = 12;
    private const CODE_FORMAT = 'alphanum';

    /**
     * @param RuleRepositoryInterface $ruleRepository
     * @param CouponGenerator $couponGenerator
     * @param TimezoneInterface $timezone
     * @param CartLink $cartLink
     * @param CouponRecipients $recipients
     */
    public function __construct(
        private readonly RuleRepositoryInterface $ruleRepository,
        private readonly CouponGenerator $couponGenerator,
        private readonly TimezoneInterface $timezone,
        private readonly CartLink $cartLink,
        private readonly CouponRecipients $recipients
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getCode(): string
    {
        return 'marketing.generate_coupon';
    }

    /**
     * @inheritDoc
     */
    public function getLabel(): string
    {
        return (string)__('Create Coupon Code');
    }

    /**
     * @inheritDoc
     */
    public function getDescription(): string
    {
        return (string)__('Creates a new coupon code that you can use in a later step, such as an email.');
    }

    /**
     * @inheritDoc
     */
    public function getGroup(): string
    {
        return (string)__('Marketing');
    }

    /**
     * @inheritDoc
     */
    public function getApplicableEntities(): array
    {
        return [];
    }

    /**
     * @inheritDoc
     */
    public function getConfigForm(): array
    {
        return [
            [
                'name' => 'rule_id',
                'label' => (string)__('Discount'),
                'type' => 'integer',
                'required' => true,
                'help' => (string)__(
                    'What the code is worth. The list has the discounts from Marketing > Cart Price Rules '
                    . 'that can create codes.'
                ),
                'options_search' => ['source' => 'coupon_rules', 'min_chars' => 0],
            ],
            [
                'name' => 'once_per',
                'label' => (string)__('Only one code per person'),
                'type' => 'text',
                'format' => 'emails',
                'required' => false,
                'help' => (string)__(
                    'Choose the email address here. Whoever already got a code from this workflow gets no second '
                    . 'one. Leave it empty to always create one.'
                ),
            ],
        ];
    }

    /**
     * @inheritDoc
     */
    public function getConfigFieldTypes(): array
    {
        return ['once_per' => self::OPTIONAL];
    }

    /**
     * @inheritDoc
     */
    public function getOutputFields(): array
    {
        return [
            'coupon_code' => (string)__('New coupon code'),
            'cart_url' => (string)__('Link to the cart, with the new code'),
        ];
    }

    /**
     * @inheritDoc
     */
    public function summarizeResult(array $output): string
    {
        $code = (string)($output['coupon_code'] ?? '');

        return (string)($code === '' ? __('Coupon code created') : __('Coupon code %1 created', $code));
    }

    /**
     * @inheritDoc
     */
    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $rule = $this->loadRule($config);
        if ($rule instanceof ActionResult) {
            return $rule;
        }
        $person = $this->stringConfig($config, 'once_per');
        $workflowId = $ctx->getExecution()->getWorkflowId();
        $step = $ctx->getDedupeKey($this->stepKey($ctx));
        if ($person !== null && !$this->recipients->claim($workflowId, $step, $person)) {
            return $this->alreadyGotOne($person);
        }
        $result = $this->createCode($ctx, (int)$rule->getRuleId());
        if ($person !== null && $result->isFailure()) {
            $this->recipients->release($workflowId, $step, $person);
        }
        return $result;
    }

    private function alreadyGotOne(string $person): ActionResult
    {
        return ActionResult::skipped((string)__('%1 already got a code from this workflow.', $person));
    }

    /**
     * @param ExecutionContextInterface $ctx
     * @param int $ruleId
     * @return ActionResult
     */
    private function createCode(ExecutionContextInterface $ctx, int $ruleId): ActionResult
    {
        try {
            $codes = $this->couponGenerator->generateCodes([
                'rule_id' => $ruleId,
                // The generator reads "qty", "quantity" would be ignored
                'qty' => 1,
                'length' => self::CODE_LENGTH,
                'format' => self::CODE_FORMAT,
            ]);
        } catch (\Exception $e) {
            return ActionResult::failure(
                (string)__('Couldn\'t create the coupon code: %1', $e->getMessage()),
                !$e instanceof LocalizedException
            );
        }
        if ($codes === []) {
            return ActionResult::failure((string)__('Magento didn\'t return a coupon code'), true);
        }

        $code = (string)reset($codes);

        return ActionResult::success([
            'coupon_code' => $code,
            'cart_url' => $this->getCartUrl($ctx, $code),
            'rule_id' => $ruleId,
        ]);
    }

    /**
     * @inheritDoc
     */
    public function simulate(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $rule = $this->loadRule($config);
        if ($rule instanceof ActionResult) {
            return $rule;
        }
        $person = $this->stringConfig($config, 'once_per');
        if ($person !== null && $this->recipients->has(
            $ctx->getExecution()->getWorkflowId(),
            $ctx->getDedupeKey($this->stepKey($ctx)),
            $person
        )) {
            return $this->alreadyGotOne($person);
        }
        return $this->simulated(
            (string)__('Create a coupon code for the rule "%1"', $rule->getName()),
            // Placeholder, so later steps that use the code work in a test run too
            [
                'coupon_code' => '[' . $this->getOutputFields()['coupon_code'] . ']',
                'cart_url' => $this->getCartUrl($ctx),
                'rule_id' => (int)$rule->getRuleId(),
            ]
        );
    }

    /**
     * To the cart the workflow is about, or else to whatever the customer has in the cart
     *
     * @param ExecutionContextInterface $ctx
     * @param string $code
     * @return string
     */
    private function getCartUrl(ExecutionContextInterface $ctx, string $code = ''): string
    {
        $isCart = ($ctx->getWorkflow()['entity_type'] ?? null) === HydrationProviderInterface::TYPE_QUOTE;

        return $this->cartLink->getUrl($ctx->getStoreId(), $isCart ? $ctx->getExecution()->getEntityId() : 0, $code);
    }

    /**
     * The chosen rule, or why it can't be used
     *
     * @param array<string, mixed> $config
     * @return RuleInterface|ActionResult
     */
    private function loadRule(array $config)
    {
        $ruleId = $this->intConfig($config, 'rule_id');
        if ($ruleId === null) {
            return $this->missingConfig('rule_id');
        }
        try {
            $rule = $this->ruleRepository->getById($ruleId);
        } catch (NoSuchEntityException $e) {
            return ActionResult::failure((string)__('The cart price rule %1 doesn\'t exist anymore', $ruleId));
        }
        if (!$rule->getIsActive()) {
            return ActionResult::failure((string)__('The cart price rule "%1" is switched off', $rule->getName()));
        }
        $end = substr((string)$rule->getToDate(), 0, 10);
        if ($end !== '' && $end < $this->timezone->date()->format('Y-m-d')) {
            return ActionResult::failure((string)__('The cart price rule "%1" ended on %2', $rule->getName(), $end));
        }
        if (!$rule->getUseAutoGeneration()) {
            return ActionResult::failure((string)__(
                'The cart price rule "%1" doesn\'t allow generated codes. Choose "Specific Coupon" and '
                . '"Use Auto Generation" in the rule.',
                $rule->getName()
            ));
        }
        return $rule;
    }
}

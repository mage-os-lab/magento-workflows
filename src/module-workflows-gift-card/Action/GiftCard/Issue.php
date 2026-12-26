<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsGiftCard\Action\GiftCard;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\GiftCard\Model\AdminCards;
use MageOS\GiftCard\Model\GiftCards;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\ConfigFieldTypesInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Model\Action\AbstractAction;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Model\Action\DailyLimit;
use MageOS\Workflows\Model\Action\OnceGuard;
use MageOS\WorkflowsGiftCard\Model\GiftCardData;

/**
 * gift_card.issue: creates a gift card, which the module emails to the
 * recipient. Needs its own permission, and the shop sets the highest amount.
 * The code never becomes part of the run.
 */
class Issue extends AbstractAction implements
    SimulateableActionInterface,
    DescribesOutputInterface,
    ConfigFieldTypesInterface
{
    private const XML_MAX_AMOUNT = 'mageos_giftcard/workflows/max_amount';
    private const XML_DAILY_AMOUNT = 'mageos_giftcard/workflows/daily_amount';
    private const MAX_DAYS = 36500;

    public function __construct(
        private readonly GiftCards $giftCards,
        private readonly AdminCards $adminCards,
        private readonly GiftCardData $giftCardData,
        private readonly OnceGuard $onceGuard,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly StoreManagerInterface $storeManager,
        private readonly TimezoneInterface $timezone,
        private readonly DailyLimit $dailyLimit
    ) {
    }

    public function getCode(): string
    {
        return 'gift_card.issue';
    }

    public function getLabel(): string
    {
        return (string) __('Issue Gift Card');
    }

    public function getDescription(): string
    {
        return (string) __('Creates a gift card and emails it to somebody.');
    }

    public function getGroup(): string
    {
        return (string) __('Gift Cards');
    }

    public function getConfigForm(): array
    {
        return [
            [
                'name' => 'amount',
                'label' => (string) __('Amount'),
                'type' => 'text',
                'kind' => 'money',
                'required' => true,
                'placeholder' => '25.00',
                'help' => (string) __(
                    'In %1, up to %2. The limit is in Stores > Configuration > Sales > Gift Cards.',
                    $this->giftCardData->getCurrency(0),
                    $this->format($this->getMaxAmount())
                ),
            ],
            [
                'name' => 'recipient_email',
                'label' => (string) __('Email address'),
                'type' => 'text',
                'required' => true,
                'placeholder' => 'jane@example.com',
                'help' => (string) __('The code goes only to this address. The run doesn\'t show it.'),
            ],
            [
                'name' => 'recipient_name',
                'label' => (string) __('Name of the recipient'),
                'type' => 'text',
                'required' => false,
            ],
            [
                'name' => 'sender_name',
                'label' => (string) __('From'),
                'type' => 'text',
                'required' => false,
                'help' => (string) __('The name that signs the message, such as your shop.'),
            ],
            [
                'name' => 'message',
                'label' => (string) __('Message'),
                'type' => 'textarea',
                'required' => false,
                'help' => (string) __('Up to 500 characters, without links.'),
            ],
            [
                'name' => 'valid_days',
                'label' => (string) __('Valid for (days)'),
                'type' => 'integer',
                'required' => false,
                'help' => (string) __('If empty, the card is valid as long as the ones you sell.'),
            ],
        ];
    }

    public function getConfigFieldTypes(): array
    {
        return ['message' => self::MESSAGE];
    }

    public function getOutputFields(): array
    {
        return [
            'gift_card_id' => (string) __('Gift card ID'),
            'code_end' => (string) __('Last 4 characters of the code'),
            'amount' => (string) __('Amount'),
            'recipient_email' => (string) __('Email address'),
        ];
    }

    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $prepared = $this->prepare($ctx, $config);
        if ($prepared instanceof ActionResult) {
            return $prepared;
        }
        [$amount, $card] = $prepared;
        // Shown as the user in the card's history
        $user = mb_substr((string) __('Workflow "%1"', $ctx->getWorkflow()['name'] ?? ''), 0, 40);
        try {
            $output = $this->onceGuard->once($ctx, $this->stepKey($ctx), function () use ($amount, $card, $user): array {
                $this->countAmount($amount);
                $code = $this->giftCards->create($amount, $card, null, $user);

                return ['gift_card_id' => $this->giftCardData->findId($code), 'code_end' => substr($code, -4)];
            });
        } catch (\OverflowException $e) {
            return ActionResult::failure($e->getMessage());
        } catch (\Exception $e) {
            // Without the message of the error, a failed query contains the code
            return $this->saveFailed((string) __('The gift card couldn\'t be created.'), $e);
        }
        return $output === null
            ? ActionResult::skipped((string) __('This step already issued the gift card'))
            : ActionResult::success(
                $output + ['amount' => $amount, 'recipient_email' => $card['recipient_email']]
            );
    }

    public function simulate(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $prepared = $this->prepare($ctx, $config);

        return $prepared instanceof ActionResult ? $prepared : $this->simulated((string) __(
            'Issue a gift card over %1 %2 to %3',
            $this->format($prepared[0]),
            $this->giftCardData->getCurrency($prepared[1]['store_id']),
            $prepared[1]['recipient_email']
        ));
    }

    /**
     * @param array<string, mixed> $config
     * @return array{0: float, 1: array<string, mixed>}|ActionResult the balance and the columns of the card
     */
    private function prepare(ExecutionContextInterface $ctx, array $config): array|ActionResult
    {
        foreach (['amount', 'recipient_email'] as $required) {
            if ($this->stringConfig($config, $required) === null) {
                return $this->missingConfig($required);
            }
        }
        $amount = $this->stringConfig($config, 'amount');
        if (!is_numeric($amount) || round((float) $amount, 2) <= 0) {
            return ActionResult::failure(
                (string) __('"%1" is not an amount above zero, such as 25.00.', $amount)
            );
        }
        if (round((float) $amount, 2) > $this->getMaxAmount()) {
            return ActionResult::failure((string) __(
                'No gift card was issued. %1 is more than the %2 a workflow may issue. '
                . 'You can change the limit in Stores > Configuration > Sales > Gift Cards.',
                $this->format((float) $amount),
                $this->format($this->getMaxAmount())
            ));
        }
        $days = $this->stringConfig($config, 'valid_days');
        if ($days !== null && (!ctype_digit($days) || (int) $days < 1 || (int) $days > self::MAX_DAYS)) {
            // Never fall back to the validity of the shop: that card may be valid for ever
            return ActionResult::failure((string) __(
                '"%1" is not a number of days between 1 and %2.',
                $days,
                self::MAX_DAYS
            ));
        }
        $storeId = $ctx->getStoreId() ?: (int) $this->storeManager->getDefaultStoreView()?->getId();
        $fields = ['balance' => $amount];
        foreach (['recipient_email', 'recipient_name', 'sender_name', 'message'] as $field) {
            $fields[$field] = $this->stringConfig($config, $field, '');
        }
        if ($days !== null) {
            $zone = $this->timezone->getConfigTimezone(ScopeInterface::SCOPE_STORE, (string) $storeId);
            $fields['expires_date'] = (new \DateTimeImmutable("+$days days", new \DateTimeZone($zone)))
                ->format('Y-m-d');
        }
        try {
            return $this->adminCards->build($fields, $storeId);
        } catch (LocalizedException $e) {
            return ActionResult::failure($e->getMessage());
        }
    }

    /**
     * In the transaction that creates the card, so both happen or none
     *
     * @throws \OverflowException
     */
    private function countAmount(float $amount): void
    {
        $limit = trim((string) $this->scopeConfig->getValue(self::XML_DAILY_AMOUNT));
        if ($limit !== '' && !$this->dailyLimit->take('gift_card', $amount, (float) $limit)) {
            throw new \OverflowException((string) __(
                'No gift card was issued. With %1 more, workflows would issue more than the %2 allowed per day. '
                . 'The limit is under Stores > Configuration > Sales > Gift Cards.',
                $this->format($amount),
                $this->format((float) $limit)
            ));
        }
    }

    private function getMaxAmount(): float
    {
        return (float) $this->scopeConfig->getValue(self::XML_MAX_AMOUNT);
    }

    private function format(float $amount): string
    {
        return number_format($amount, 2, '.', '');
    }
}

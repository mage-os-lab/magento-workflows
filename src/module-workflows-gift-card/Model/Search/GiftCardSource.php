<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsGiftCard\Model\Search;

use MageOS\Workflows\Model\Search\Field;
use MageOS\Workflows\Model\Search\RecordSource;
use MageOS\WorkflowsGiftCard\Model\GiftCardData;
use MageOS\WorkflowsGiftCard\Model\GiftCardOptions;

class GiftCardSource extends RecordSource
{
    public function __construct(
        private readonly GiftCardOptions $options
    ) {
    }

    public function getLabel(): string
    {
        return (string) __('Gift Cards');
    }

    public function getDescription(): string
    {
        return (string) __('Finds gift cards, for example those with an open balance.');
    }

    public function getRecordType(): string
    {
        return GiftCardData::ENTITY_TYPE;
    }

    public function getTable(): string
    {
        return 'mageos_giftcard';
    }

    public function getIdColumn(): string
    {
        return 'giftcard_id';
    }

    public function getAclResource(): string
    {
        return 'MageOS_GiftCard::cards';
    }

    public function getScopeFields(): array
    {
        return ['store' => 'store_id', 'all' => true];
    }

    public function getFields(): array
    {
        return [
            'code_end' => Field::text((string) __('Last 4 Characters of the Code'), GiftCardData::CODE_END),
            'balance' => Field::number((string) __('Balance'), 'main.balance'),
            'initial_balance' => Field::number((string) __('Balance When Issued'), 'main.initial_balance'),
            'status' => Field::select(
                (string) __('Status'),
                GiftCardData::STATUS,
                $this->options->getStatuses(...)
            ),
            'holder_email' => Field::text((string) __('Email of the Holder'), GiftCardData::HOLDER_EMAIL),
            'recipient_name' => Field::text((string) __('Name of the Recipient'), 'main.recipient_name'),
            'recipient_email' => Field::text((string) __('Email of the Recipient'), 'main.recipient_email'),
            'sender_name' => Field::text((string) __('Name of the Sender'), 'main.sender_name'),
            'order_number' => Field::text((string) __('Order the Card Was Bought In'), 'bought_in.increment_id'),
            'customer_id' => Field::number((string) __('Customer ID of the Owner'), 'main.customer_id'),
            'created_at' => Field::date((string) __('Created'), 'main.created_at'),
            'sent_at' => Field::date((string) __('Emailed At'), 'main.sent_at'),
            'expires_at' => Field::date((string) __('Expires At'), 'main.expires_at'),
            'store_id' => Field::select(
                (string) __('Store View'),
                'COALESCE(main.store_id, 0)',
                $this->options->getStoreViews(...)
            ),
        ];
    }

    public function getJoins(): array
    {
        return GiftCardData::JOINS;
    }
}

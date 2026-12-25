<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsNewsletter\Model;

use Magento\Newsletter\Model\Subscriber;

/**
 * The status of newsletter subscribers in the words of Magento's own list
 */
class SubscriberStatus
{
    /**
     * Not translated, because events contain them
     *
     * @var array<int, string>
     */
    public const LABELS = [
        Subscriber::STATUS_SUBSCRIBED => 'Subscribed',
        Subscriber::STATUS_NOT_ACTIVE => 'Not Active',
        Subscriber::STATUS_UNSUBSCRIBED => 'Unsubscribed',
        Subscriber::STATUS_UNCONFIRMED => 'Unconfirmed',
    ];

    /**
     * Readable label for a status code ('Unknown' for anything unmapped).
     */
    public static function label(int $status): string
    {
        return self::LABELS[$status] ?? 'Unknown';
    }

    /**
     * Value/label option rows for a select condition/attribute, labels
     * __()-wrapped for the admin form.
     *
     * @return array<int, array{value: int, label: \Magento\Framework\Phrase}>
     */
    public static function options(): array
    {
        $options = [];
        foreach (self::LABELS as $value => $label) {
            $options[] = ['value' => $value, 'label' => __($label)];
        }
        return $options;
    }
}

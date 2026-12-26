<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsGiftCard\Model;

use Magento\Store\Model\System\Store;

/**
 * The choices for conditions
 */
class GiftCardOptions
{
    public function __construct(
        private readonly Store $store
    ) {
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public function getStatuses(): array
    {
        return [
            ['value' => 'active', 'label' => (string) __('Active')],
            ['value' => 'used_up', 'label' => (string) __('Used Up')],
            ['value' => 'expired', 'label' => (string) __('Expired')],
            ['value' => 'disabled', 'label' => (string) __('Disabled')],
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function getStoreViews(): array
    {
        return $this->store->getStoreValuesForForm();
    }
}

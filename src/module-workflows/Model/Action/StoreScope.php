<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Action;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;

/**
 * The "for which store view" field that actions share.
 */
class StoreScope
{
    public const FIELD = 'store_id';
    public const EVENT_STORE = 'event';

    public function __construct(
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * @return array<string, mixed> getConfigForm() field
     */
    public function getField(string $default = self::EVENT_STORE): array
    {
        $options = [
            ['value' => self::EVENT_STORE, 'label' => (string)__('Store view where it happened')],
            ['value' => '0', 'label' => (string)__('All store views')],
        ];
        $websites = $this->storeManager->getWebsites();
        foreach ($this->storeManager->getStores() as $store) {
            $website = $websites[$store->getWebsiteId()] ?? null;
            $options[] = [
                'value' => (string)$store->getId(),
                'label' => count($websites) > 1 && $website !== null
                    ? $website->getName() . ': ' . $store->getName()
                    : (string)$store->getName(),
            ];
        }
        return [
            'name' => self::FIELD,
            'label' => (string)__('Store view'),
            'type' => 'select',
            'required' => false,
            'default' => $default,
            'options' => $options,
        ];
    }

    /**
     * @param array<string, mixed> $config
     * @throws LocalizedException when the configured store view was deleted
     */
    public function resolve(
        array $config,
        ExecutionContextInterface $ctx,
        string $default = self::EVENT_STORE
    ): int {
        $value = trim((string)($config[self::FIELD] ?? ''));
        $value = $value === '' ? $default : $value;
        if ($value === self::EVENT_STORE) {
            // With a single store view Magento keeps every value under "all store views"
            return $this->storeManager->hasSingleStore() ? 0 : $ctx->getStoreId();
        }
        try {
            return (int)$this->storeManager->getStore(ctype_digit($value) ? (int)$value : $value)->getId();
        } catch (NoSuchEntityException $e) {
            throw new LocalizedException(__('The store view "%1" no longer exists.', $value), $e);
        }
    }

    /**
     * Whether values can differ from those for all store views. With a single store view they are the same.
     */
    public function hasOwnValues(int $storeId): bool
    {
        return $storeId !== 0 && !$this->storeManager->hasSingleStore();
    }

    public function getName(int $storeId): string
    {
        return $storeId === 0
            ? (string)__('all store views')
            : (string)$this->storeManager->getStore($storeId)->getName();
    }
}

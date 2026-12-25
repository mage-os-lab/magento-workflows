<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsActionsCore\Model;

use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Variable\Model\ResourceModel\Variable as VariableResource;
use Magento\Variable\Model\Variable;
use Magento\Variable\Model\VariableFactory;

/**
 * Reads and writes the values of Magento's custom variables.
 */
class CustomVariables
{
    public function __construct(
        private readonly VariableFactory $variableFactory,
        private readonly VariableResource $variableResource,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * The variable with its value for a store view, 0 is the value for all of them
     *
     * @throws LocalizedException
     */
    public function get(string $code, int $storeId): Variable
    {
        $variable = $this->variableFactory->create()->setStoreId($storeId);
        $this->variableResource->loadByCode($variable, $code);
        if (!$variable->getId()) {
            throw new LocalizedException(
                __('There is no custom variable "%1". Add it under System > Custom Variables first.', $code)
            );
        }
        return $variable->setStoreId($storeId);
    }

    /**
     * Whether the store view the variable was loaded for has a value of its own
     */
    public function hasOwnValue(Variable $variable): bool
    {
        $prefix = (int)$variable->getStoreId() > 0 ? 'store_' : '';
        return (string)$variable->getData($prefix . 'plain_value') !== ''
            || (string)$variable->getData($prefix . 'html_value') !== '';
    }

    /**
     * @throws \Exception
     */
    public function save(Variable $variable, string $value): void
    {
        // An HTML value wins over the text in the shop, so it has to say the same. The text can come
        // from a customer and is never used as HTML.
        $hasHtml = (string)$variable->getData('html_value') !== '';
        $html = nl2br(htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
        $variable->setData('plain_value', $value);
        $variable->setData('html_value', $hasHtml ? $html : null);
        $this->variableResource->save($variable);
    }

    /**
     * The store views with a value of their own, 0 for the common one. All of them when asked for 0.
     *
     * @return int[]
     * @throws LocalizedException
     */
    public function getStoresWithValue(string $code, int $storeId): array
    {
        $storeIds = $storeId > 0 ? [$storeId] : [...array_keys($this->storeManager->getStores()), 0];
        return array_values(array_filter(
            array_map('intval', $storeIds),
            fn (int $id) => $this->hasOwnValue($this->get($code, $id))
        ));
    }

    /**
     * Store views without a value fall back to the common one
     *
     * @param string $code
     * @param int[] $storeIds
     * @throws \Exception
     */
    public function clear(string $code, array $storeIds): void
    {
        foreach ($storeIds as $storeId) {
            // Magento finds the values of store views only through the common one, so that is emptied, not deleted
            $this->variableResource->save($this->get($code, $storeId)->addData(
                $storeId === 0 ? ['plain_value' => '', 'html_value' => ''] : ['use_default_value' => true]
            ));
        }
    }
}

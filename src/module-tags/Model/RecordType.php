<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Model;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;

/**
 * What can have tags
 */
enum RecordType: string
{
    case Order = 'order';
    case Customer = 'customer';
    case Product = 'product';

    /**
     * @throws LocalizedException
     */
    public static function fromName(string $name): self
    {
        return self::tryFrom($name)
            ?? throw new LocalizedException(__('"%1" can\'t have tags. Use order, customer or product.', $name));
    }

    /**
     * The table that says which record has which tag
     */
    public function getLinkTable(): string
    {
        return 'mageos_tag_' . $this->value;
    }

    public function getRecordTable(): string
    {
        return match ($this) {
            self::Order => 'sales_order',
            self::Customer => 'customer_entity',
            self::Product => 'catalog_product_entity',
        };
    }

    /**
     * The permission to open such a record in the admin
     */
    public function getViewResource(): string
    {
        return match ($this) {
            self::Order => 'Magento_Sales::actions_view',
            self::Customer => 'Magento_Customer::manage',
            self::Product => 'Magento_Catalog::products',
        };
    }

    /**
     * The permission to change the tags of such a record
     */
    public function getChangeResource(): string
    {
        return 'MageOS_Tags::' . $this->value . '_tags';
    }

    public function describeMissing(int $recordId): Phrase
    {
        return match ($this) {
            self::Order => __('There\'s no order with the ID %1.', $recordId),
            self::Customer => __('There\'s no customer with the ID %1.', $recordId),
            self::Product => __('There\'s no product with the ID %1.', $recordId),
        };
    }
}

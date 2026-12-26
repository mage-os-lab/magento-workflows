<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTags\Model;

use Magento\Framework\UrlInterface;
use MageOS\Tags\Model\RecordPermission;
use MageOS\Workflows\Api\EditorConfigProviderInterface;
use MageOS\WorkflowsCatalog\Model\Rule\Condition\Product\Attribute as ProductAttribute;
use MageOS\WorkflowsCustomer\Model\Rule\Condition\Customer\Attribute as CustomerAttribute;
use MageOS\WorkflowsSales\Model\Rule\Condition\Order\Attribute as OrderAttribute;

/**
 * The editor suggests the tags of the shop, for the records this person can open.
 */
class EditorConfig implements EditorConfigProviderInterface
{
    /** Where tags are typed: actions, searches and conditions */
    private const PLACES = [
        'order' => ['order.add_tags', 'order.remove_tags', 'data.find_orders', OrderAttribute::class],
        'customer' => ['customer.add_tags', 'customer.remove_tags', 'data.find_customers', CustomerAttribute::class],
        'product' => ['product.add_tags', 'product.remove_tags', 'data.find_products', ProductAttribute::class],
    ];

    public function __construct(
        private readonly RecordPermission $permission,
        private readonly UrlInterface $url
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getConfig(): array
    {
        $endpoints = [];
        foreach (self::PLACES as $type => $places) {
            if (!$this->permission->canView($type)) {
                continue;
            }
            $url = $this->url->getUrl('mageos_tags/record/suggest', ['type' => $type]);
            foreach ($places as $place) {
                $endpoints['suggest:' . $place . '/tags'] = $url;
            }
        }
        return ['endpoints' => $endpoints];
    }
}

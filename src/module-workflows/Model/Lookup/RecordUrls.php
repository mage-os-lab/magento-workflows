<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Lookup;

use Magento\Backend\Model\UrlInterface;

/**
 * Where the admin shows an order, a customer or a product
 */
class RecordUrls
{
    /** Admin route and name of its ID parameter */
    private const ROUTES = [
        'sales_order' => ['sales/order/view', 'order_id'],
        'customer' => ['customer/index/edit', 'id'],
        'catalog_product' => ['catalog/product/edit', 'id'],
        'catalog_category' => ['catalog/category/edit', 'id'],
        'salesrule' => ['sales_rule/promo_quote/edit', 'id'],
        'review' => ['review/product/edit', 'id'],
        'cms_page' => ['cms/page/edit', 'page_id'],
        'cms_block' => ['cms/block/edit', 'block_id'],
    ];

    /** Magento opens these from anywhere. In a shop with secret keys all others lead to the dashboard. */
    private const OPEN_FROM_LINKS = ['sales_order', 'catalog_product', 'review'];

    /**
     * @param array<string, string> $routes entity type => admin route and its ID parameter: "company/company/edit/id".
     *     For record types of other packages.
     */
    public function __construct(
        private readonly UrlInterface $backendUrl,
        private readonly array $routes = []
    ) {
    }

    /**
     * For a page of the admin
     *
     * @return string nothing when the admin has no page for such a record
     */
    public function get(string $entityType, int $entityId): string
    {
        return $this->build($entityType, $entityId, []);
    }

    /**
     * For an email or a notice. Whoever opens it signs in first.
     *
     * @return string nothing when that wouldn't lead to the record
     */
    public function getLink(string $entityType, int $entityId): string
    {
        return $this->canLinkTo($entityType)
            ? $this->build($entityType, $entityId, ['_nosecret' => true, '_nosid' => true])
            : '';
    }

    public function canLinkTo(string $entityType): bool
    {
        return in_array($entityType, self::OPEN_FROM_LINKS, true)
            || ($this->getRoute($entityType)[0] !== '' && !$this->backendUrl->useSecretKey());
    }

    /**
     * @param array<string, bool> $options
     */
    private function build(string $entityType, int $entityId, array $options): string
    {
        [$route, $parameter] = $this->getRoute($entityType);

        return $route === '' || $entityId <= 0
            ? ''
            : $this->backendUrl->getUrl($route, [$parameter => $entityId] + $options);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function getRoute(string $entityType): array
    {
        $registered = explode('/', (string) ($this->routes[$entityType] ?? ''));
        $parameter = (string) array_pop($registered);

        return self::ROUTES[$entityType] ?? [implode('/', $registered), $parameter];
    }
}

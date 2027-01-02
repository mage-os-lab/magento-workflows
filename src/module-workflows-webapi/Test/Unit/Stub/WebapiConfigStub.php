<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsWebapi\Test\Unit\Stub;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Webapi\Model\ConfigInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;

/**
 * Four routes: one to read, one to save, one for customers and one that hands out tokens.
 */
class WebapiConfigStub implements ConfigInterface
{
    public function getServices()
    {
        $orders = 'Magento\Sales\Api\OrderManagementInterface';
        return ['routes' => [
            '/V1/orders/:id/comments' => [
                'POST' => $this->route($orders, 'addComment', 'Magento_Sales::comment'),
                'GET' => $this->route($orders, 'getCommentsList', 'Magento_Sales::actions_view'),
            ],
            '/V1/orders/' => ['GET' => $this->route($orders, 'getList', 'Magento_Sales::actions_view')],
            '/V1/customers/me' => ['GET' => $this->route('Magento\Customer\Api\X', 'getById', 'self')],
            '/V1/integration/admin/token' => [
                'POST' => $this->route('\Magento\Integration\Api\AdminTokenServiceInterface', 'create', 'anonymous'),
            ],
            '/V1/workflows' => [
                'POST' => $this->route(WorkflowRepositoryInterface::class, 'save', 'MageOS_Workflows::manage'),
            ],
            '/V1/products/:sku' => [
                'PUT' => $this->route(ProductRepositoryInterface::class, 'save', 'Magento_Catalog::products'),
                'GET' => $this->route(ProductRepositoryInterface::class, 'get', 'Magento_Catalog::products'),
            ],
        ]];
    }

    /**
     * @return array<string, mixed>
     */
    private function route(string $class, string $method, string $resource): array
    {
        return [
            'service' => ['class' => $class, 'method' => $method],
            'resources' => [$resource => true],
            'parameters' => [],
        ];
    }
}

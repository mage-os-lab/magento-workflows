<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsWebapi\Test\Integration\Model;

use MageOS\WorkflowsWebapi\Model\ActingIntegration;
use MageOS\WorkflowsWebapi\Model\Integrations;
use Magento\Backend\Model\Auth;
use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\Api\ExtensionAttributesInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Integration\Api\IntegrationServiceInterface;
use Magento\TestFramework\Bootstrap as TestBootstrap;
use Magento\TestFramework\Helper\Bootstrap;
use PHPUnit\Framework\TestCase;

/**
 * Newer versions of Magento only load the rules of one role at a time, so the
 * permissions of an integration and of the person who is logged in must not mix.
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 */
class IntegrationsTest extends TestCase
{
    /**
     * @magentoDataFixture Magento/Catalog/_files/product_simple.php
     */
    public function testNestedProductRespectsAttributePermissions(): void
    {
        $om = Bootstrap::getObjectManager();
        $service = $om->get(IntegrationServiceInterface::class);
        $catalog = (int)$service->create([
            'name' => 'Catalog only', 'status' => 1, 'all_resources' => 0, 'resource' => ['Magento_Catalog::products'],
        ])->getId();
        $all = (int)$service->create(['name' => 'Full access', 'status' => 1, 'all_resources' => 1])->getId();
        $nested = new NestedProduct($om->get(ProductRepositoryInterface::class)->get('simple'));
        $processor = $om->get('MageOS\WorkflowsWebapi\Model\ExtensionAttributesProcessor');
        $read = static fn () => $processor->buildOutputDataArray($nested, NestedProduct::class);
        $acting = $om->get(ActingIntegration::class);
        $full = $acting->run($all, $read);
        self::assertArrayHasKey('stock_item', $full['product']['extension_attributes']);
        $limited = $acting->run($catalog, $read);
        self::assertSame('simple', $limited['product']['sku']);
        self::assertArrayNotHasKey('stock_item', $limited['product']['extension_attributes'] ?? []);
    }

    public function testPutOverridesTheOptionIdUsingOnlyOrderedPlaceholders(): void
    {
        $om = Bootstrap::getObjectManager();
        $route = $om->get(\MageOS\WorkflowsWebapi\Model\Routes::class)
            ->get('PUT /V1/configurable-products/:sku/options/:id');
        self::assertNotNull($route);
        $data = $om->get(\Magento\Webapi\Controller\Rest\ParamsOverrider::class)->overrideRequestBodyIdWithPathParam(
            $route->pathParameters(['id' => '5', 'sku' => 'parent', 'other' => '8']),
            ['option' => ['id' => 9]],
            $route->serviceClass,
            $route->serviceMethod
        );
        self::assertSame('5', (string)$data['option']['id']);
    }

    public function testPermissionsOfAPersonAndOfIntegrationsDontMix(): void
    {
        $objectManager = Bootstrap::getObjectManager();
        $objectManager->get(Auth::class)->login(TestBootstrap::ADMIN_NAME, TestBootstrap::ADMIN_PASSWORD);
        $service = $objectManager->get(IntegrationServiceInterface::class);
        $everything = (int) $service->create(['name' => 'Everything', 'status' => 1, 'all_resources' => 1])->getId();
        $orders = (int) $service->create([
            'name' => 'Orders', 'status' => 1, 'all_resources' => 0, 'resource' => ['Magento_Sales::actions_view'],
        ])->getId();
        $integrations = $objectManager->create(Integrations::class);
        $person = $objectManager->get(AuthorizationInterface::class);

        for ($i = 0; $i < 2; $i++) {
            self::assertTrue($person->isAllowed('MageOS_Workflows::manage'));
            self::assertTrue($integrations->hasFullAccess($everything));
            self::assertFalse($integrations->hasFullAccess($orders));
            self::assertTrue($integrations->isAllowed($orders, ['Magento_Sales::actions_view']));
        }
    }
}

class NestedProduct implements ExtensionAttributesInterface
{
    public function __construct(private readonly ProductInterface $product)
    {
    }

    /**
     * @return \Magento\Catalog\Api\Data\ProductInterface
     */
    public function getProduct(): ProductInterface
    {
        return $this->product;
    }
}

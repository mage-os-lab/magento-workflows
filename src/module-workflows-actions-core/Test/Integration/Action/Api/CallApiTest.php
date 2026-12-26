<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsActionsCore\Test\Integration\Action\Api;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Integration\Api\IntegrationServiceInterface;
use Magento\Integration\Model\Integration;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;
use MageOS\WorkflowsActionsCore\Test\Integration\Action\ActionTestCase;
use MageOS\WorkflowsWebapi\Action\Api\CallApi;

/**
 * Real REST services with the permissions of a real integration.
 *
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class CallApiTest extends ActionTestCase
{
    use WorkflowEngineTestTrait;

    private int $workflowId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->workflowId = $this->insertWorkflowRow([
            'enabled_by_integration_id' => $this->createIntegration([
                'MageOS_Workflows::enable',
                'Magento_Catalog::catalog',
                'Magento_Catalog::products',
                'Magento_Backend::store',
            ]),
        ]);
    }

    /**
     * @magentoDataFixture Magento/Catalog/_files/product_simple.php
     */
    public function testAProductIsReadChangedAndDeleted(): void
    {
        $catalog = $this->createIntegration(['Magento_Catalog::catalog', 'Magento_Catalog::products']);

        $read = $this->call('GET /V1/products/:sku', $catalog, 'sku = simple');
        $this->assertTrue($read->isSuccess(), (string)$read->getError());
        $this->assertSame('Simple Product', $read->getOutput()['response']['name']);
        // needs the stock permission, like in the REST API
        $this->assertArrayNotHasKey('stock_item', $read->getOutput()['response']['extension_attributes'] ?? []);

        $saved = $this->call('PUT /V1/products/:sku', $catalog, 'sku = simple', '{"product": {"name": "By API"}}');
        $this->assertTrue($saved->isSuccess(), (string)$saved->getError());
        $repository = $this->resolve(ProductRepositoryInterface::class);
        $this->assertSame('By API', $repository->get('simple', false, 0, true)->getName());

        $deleted = $this->call('DELETE /V1/products/:sku', $catalog, 'sku = simple');
        $this->assertTrue($deleted->getOutput()['response'], (string)$deleted->getError());
        $this->expectException(NoSuchEntityException::class);
        $repository->get('simple', false, 0, true);
    }

    /**
     * @magentoDataFixture Magento/Catalog/_files/product_simple.php
     */
    public function testMissingPermissionsAreRespected(): void
    {
        $orders = $this->createIntegration(['Magento_Sales::sales', 'Magento_Sales::comment']);
        $catalog = $this->createIntegration(['Magento_Catalog::catalog', 'Magento_Catalog::products']);
        $sleeping = $this->createIntegration(['Magento_Catalog::products'], Integration::STATUS_INACTIVE);
        $body = '{"product": {"custom_attributes": [{"attribute_code": "page_layout", "value": "1column"}]}}';

        foreach ([
            'It needs the permission Magento_Catalog::products' => [$orders, '{"product": {"name": "No"}}'],
            'isn\'t active' => [$sleeping, '{"product": {"name": "No"}}'],
            'design attributes' => [$catalog, $body],
        ] as $message => [$integrationId, $data]) {
            $result = $this->call('PUT /V1/products/:sku', $integrationId, 'sku = simple', $data);
            $this->assertStringContainsString($message, (string)$result->getError());
            $this->assertFalse($result->isRetryable());
        }
        $product = $this->resolve(ProductRepositoryInterface::class)->get('simple', false, 0, true);
        $this->assertSame('Simple Product', $product->getName());
        // the permissions end with the call
        $this->assertFalse($this->resolve(AuthorizationInterface::class)->isAllowed('Magento_Catalog::products'));
    }

    public function testFullAccessNeedsConsent(): void
    {
        $all = $this->createIntegration([], Integration::STATUS_ACTIVE, 1);

        $this->assertStringContainsString(
            'may do everything',
            (string)$this->call('GET /V1/store/storeViews', $all)->getError()
        );
        $allowed = $this->call('GET /V1/store/storeViews', $all, '', '', ['allow_full_access' => '1']);
        $this->assertTrue($allowed->isSuccess(), (string)$allowed->getError());
    }

    /**
     * @param string[] $resources
     */
    private function createIntegration(array $resources, int $status = Integration::STATUS_ACTIVE, int $all = 0): int
    {
        return (int)$this->resolve(IntegrationServiceInterface::class)->create([
            'name' => uniqid('Workflow '),
            'status' => $status,
            'all_resources' => $all,
            'resource' => $resources,
        ])->getId();
    }

    /**
     * @param array<string, string> $config
     */
    private function call(
        string $route,
        int $integrationId,
        string $params = '',
        string $body = '',
        array $config = []
    ): ActionResultInterface {
        // a new run each time: a step sends the same call only once
        $ctx = $this->buildContext(1, 1, 's1', uniqid('', true), workflow: ['id' => $this->workflowId]);
        return $this->resolve(CallApi::class)->execute($ctx, $config + [
            'route' => $route,
            'integration_id' => (string)$integrationId,
            'params' => $params,
            'body' => $body,
        ]);
    }
}

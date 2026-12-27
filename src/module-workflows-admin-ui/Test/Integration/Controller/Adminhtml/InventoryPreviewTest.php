<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Test\Integration\Controller\Adminhtml;

use Magento\Framework\Acl\Builder;
use Magento\Framework\Data\Form\FormKey;
use Magento\TestFramework\TestCase\AbstractBackendController;
use MageOS\WorkflowsAdminUi\Model\Editor\ReportConfig;

/**
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class InventoryPreviewTest extends AbstractBackendController
{
    /** @var string */
    protected $uri = 'backend/mageos_workflows/data/inventoryPreview';

    /** @var string */
    protected $resource = 'MageOS_Workflows::dry_run';

    /** @var string */
    protected $httpMethod = 'POST';

    /**
     * @magentoDataFixture Magento/Catalog/_files/product_simple.php
     */
    public function testCheckingStockIsIndependentOfPermissionToSeeOrders(): void
    {
        $this->_objectManager->get(Builder::class)->getAcl()
            ->deny($this->_auth->getUser()->getRoles(), 'Magento_Sales::actions_view');
        self::assertArrayHasKey(
            'inventoryPreview',
            $this->_objectManager->get(ReportConfig::class)->getConfig()['endpoints']
        );
        $answer = $this->ask(['sort' => 'quantity', 'group_by' => 'sku'], [], 'inventory');
        self::assertSame(200, $this->getResponse()->getHttpResponseCode());
        self::assertGreaterThan(0, $answer['total']);
        self::assertSame(['label', 'value', 'number'], array_keys($answer['rows'][0]));
        self::assertSame('', $answer['currency']);
        self::assertSame('', $answer['from']);
        self::assertStringContainsString('no-store', $this->getResponse()->getHeader('Cache-Control')->getFieldValue());
    }

    /**
     * @magentoDataFixture Magento/Catalog/_files/product_simple.php
     */
    public function testTheQueryPreviewShowsOnlyTheSelectedMeasures(): void
    {
        $answer = $this->ask([
            'report_mode' => 'query', 'query' => "FROM inventory SHOW products, quantity WHERE sku = 'simple'",
        ], [], 'inventory');
        self::assertSame(200, $this->getResponse()->getHttpResponseCode());
        self::assertSame(['Distinct products', 'Quantity on hand'], $answer['columns']);
        self::assertCount(1, $answer['rows']);
        self::assertSame('1', $answer['rows'][0]['cells'][0]);
        self::assertCount(2, $answer['rows'][0]['cells']);
    }

    public function testTheButtonAndRequestRequireProductAccess(): void
    {
        $this->_objectManager->get(Builder::class)->getAcl()
            ->deny($this->_auth->getUser()->getRoles(), 'Magento_Catalog::products');
        self::assertArrayNotHasKey(
            'inventoryPreview',
            $this->_objectManager->get(ReportConfig::class)->getConfig()['endpoints'] ?? []
        );
        $answer = $this->ask([], [], 'inventory');
        self::assertSame(403, $this->getResponse()->getHttpResponseCode());
        self::assertArrayNotHasKey('rows', $answer);
    }

    public function testTheInventoryRouteCannotSelectASalesReport(): void
    {
        $answer = $this->ask([], [], 'sales');
        self::assertSame(400, $this->getResponse()->getHttpResponseCode());
        self::assertSame(['error'], array_keys($answer));
    }

    /**
     * @param array<string,mixed> $settings
     * @param mixed[] $websites
     * @return array<string,mixed>
     */
    private function ask(array $settings, array $websites = [], ?string $grouped = null): array
    {
        $this->getRequest()->setMethod('POST')->setPostValue([
            'form_key' => $this->_objectManager->get(FormKey::class)->getFormKey(),
            'report' => json_encode(compact('settings', 'websites', 'grouped'), JSON_THROW_ON_ERROR),
        ]);
        $this->dispatch($this->uri);
        return (array) json_decode((string) $this->getResponse()->getBody(), true);
    }
}

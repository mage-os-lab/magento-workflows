<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Test\Integration\Controller\Adminhtml;

use Magento\Framework\Acl\Builder;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Data\Form\FormKey;
use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\TestCase\AbstractBackendController;
use MageOS\WorkflowsAdminUi\Model\Editor\ReportConfig;

/**
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class ProductVisitsPreviewTest extends AbstractBackendController
{
    /** @var string */
    protected $uri = 'backend/mageos_workflows/data/productVisitsPreview';

    /** @var string */
    protected $resource = 'MageOS_Workflows::dry_run';

    /** @var string */
    protected $httpMethod = 'POST';

    /**
     * @magentoConfigFixture default/reports/options/enabled 1
     * @magentoConfigFixture default/reports/options/product_view_enabled 1
     */
    public function testThePreviewHasNoVisitorOrProductIdentifiers(): void
    {
        $resource = $this->_objectManager->get(ResourceConnection::class);
        $store = $this->_objectManager->get(StoreManagerInterface::class)->getDefaultStoreView();
        $resource->getConnection()->insert($resource->getTableName('report_event'), [
            'store_id' => $store->getId(), 'subject_id' => 871288, 'subtype' => 1,
            'event_type_id' => 1, 'object_id' => 774155, 'logged_at' => '2024-06-07 12:00:00',
        ]);
        $answer = $this->ask([
            'group_by' => 'audience', 'period' => 'custom', 'from' => '2024-06-06', 'to' => '2024-06-08',
        ], [(int) $store->getWebsiteId()], 'visits');
        self::assertSame(200, $this->getResponse()->getHttpResponseCode());
        self::assertSame([['label' => 'Guests', 'value' => '1', 'number' => 1]], $answer['rows']);
        self::assertSame('visits', $answer['metric']);
        self::assertStringNotContainsString('871288', (string) $this->getResponse()->getBody());
        self::assertStringNotContainsString('774155', (string) $this->getResponse()->getBody());
        self::assertStringContainsString('no-store', $this->getResponse()->getHeader('Cache-Control')->getFieldValue());
    }

    /**
     * @magentoConfigFixture default/reports/options/enabled 1
     * @magentoConfigFixture default/reports/options/product_view_enabled 1
     */
    public function testTheQueryReturnsOnlyAggregatesEvenOnQuietDays(): void
    {
        $answer = $this->ask([
            'report_mode' => 'query', 'query' => 'FROM product_visits SHOW visits, views SINCE 2024-06-06 UNTIL 2024-06-08',
        ], [], 'visits');
        self::assertSame(200, $this->getResponse()->getHttpResponseCode());
        self::assertSame(['Product visits started', 'Product views'], $answer['columns']);
        self::assertSame([['cells' => ['0', '0']]], $answer['rows']);
    }

    public function testTheCatalogPermissionDoesNotGrantAccessToVisits(): void
    {
        $this->_objectManager->get(Builder::class)->getAcl()
            ->deny($this->_auth->getUser()->getRoles(), 'Magento_Reports::viewed');
        self::assertArrayNotHasKey(
            'productVisitsPreview',
            $this->_objectManager->get(ReportConfig::class)->getConfig()['endpoints'] ?? []
        );
        $answer = $this->ask([], [], 'visits');
        self::assertSame(403, $this->getResponse()->getHttpResponseCode());
        self::assertArrayNotHasKey('rows', $answer);
    }

    public function testTheRouteDoesNotAcceptIndividualVisitorFilters(): void
    {
        $answer = $this->ask(['conditions' => '{}'], [], 'visits');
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

<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Test\Integration\Controller\Adminhtml;

use Magento\Framework\Acl\Builder;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Data\Form\FormKey;
use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\TestCase\AbstractBackendController;
use MageOS\WorkflowsAdminUi\Model\Editor\SalesConfig;

/**
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class SalesPreviewTest extends AbstractBackendController
{
    /** @var string */
    protected $uri = 'backend/mageos_workflows/data/salesPreview';

    /** @var string */
    protected $resource = 'MageOS_Workflows::dry_run';

    /** @var string */
    protected $httpMethod = 'POST';

    public function testPreviewRowsHaveNoRecordsAndHonorTheDraftScopeAndLimit(): void
    {
        $resource = $this->_objectManager->get(ResourceConnection::class);
        $db = $resource->getConnection();
        $store = $this->_objectManager->get(StoreManagerInterface::class)->getDefaultStoreView();
        $currency = $this->_objectManager->get(ScopeConfigInterface::class)->getValue('currency/options/base');
        foreach ([[(int) $store->getId(), 75], [(int) $store->getId(), 40], [0, 900]] as $i => [$id, $amount]) {
            $db->insert($resource->getTableName('sales_order'), [
                'increment_id' => 'Grouped-preview-' . $i, 'state' => 'processing', 'status' => 'grouped_' . $i,
                'store_id' => $id, 'created_at' => '2024-06-08 12:00:00', 'base_currency_code' => $currency,
                'base_total_paid' => $amount, 'customer_email' => 'hidden@example.com',
            ]);
        }
        $answer = $this->ask([
            'period' => 'custom', 'from' => '2024-06-07', 'to' => '2024-06-09', 'group_by' => 'status',
            'sort' => 'paid', 'limit' => '1',
        ], [(int) $store->getWebsiteId()], 'sales');
        self::assertSame(200, $this->getResponse()->getHttpResponseCode());
        self::assertSame('paid', $answer['metric']);
        self::assertSame(2, $answer['total']);
        self::assertCount(1, $answer['rows']);
        self::assertSame(['label', 'value', 'number'], array_keys($answer['rows'][0]));
        self::assertSame('grouped_0', $answer['rows'][0]['label']);
        self::assertSame(75, $answer['rows'][0]['number']);
        self::assertStringContainsString('no-store', $this->getResponse()->getHeader('Cache-Control')->getFieldValue());
        self::assertStringNotContainsString('hidden@example.com', (string) $this->getResponse()->getBody());
    }

    public function testQueryPreviewOnlyExposesSelectedColumnsInTheChosenScope(): void
    {
        $resource = $this->_objectManager->get(ResourceConnection::class);
        $store = $this->_objectManager->get(StoreManagerInterface::class)->getDefaultStoreView();
        $currency = $this->_objectManager->get(ScopeConfigInterface::class)->getValue('currency/options/base');
        foreach ([(int) $store->getId(), 0] as $i => $id) {
            $resource->getConnection()->insert($resource->getTableName('sales_order'), [
                'increment_id' => 'Projected-preview-' . $i, 'state' => 'processing', 'status' => 'proj_' . $i,
                'store_id' => $id, 'created_at' => '2024-06-08 12:00:00', 'base_currency_code' => $currency,
                'base_total_paid' => $id ? 99 : 399, 'customer_email' => 'hidden@example.com',
            ]);
        }
        $answer = $this->ask([
            'report_mode' => 'query', 'query' => 'FROM payments SHOW orders, total_payments '
                . 'SINCE 2024-06-07 UNTIL 2024-06-09',
        ], [(int) $store->getWebsiteId()], 'sales');
        self::assertSame(200, $this->getResponse()->getHttpResponseCode());
        self::assertSame(['Orders', 'Amount paid'], $answer['columns']);
        self::assertCount(1, $answer['rows']);
        self::assertSame('1', $answer['rows'][0]['cells'][0]);
        self::assertStringContainsString('99.00', $answer['rows'][0]['cells'][1]);
        self::assertStringContainsString('no-store', $this->getResponse()->getHeader('Cache-Control')->getFieldValue());
        self::assertStringNotContainsString('hidden@example.com', (string) $this->getResponse()->getBody());
        $renamed = $this->ask([
            'report_mode' => 'query', 'query' => 'FROM payments SHOW orders AS purchases, total_payments AS receipts '
                . 'SINCE 2024-06-07 UNTIL 2024-06-09',
        ], [(int) $store->getWebsiteId()], 'sales');
        self::assertSame(['Purchases (Orders)', 'Receipts (Amount paid)'], $renamed['columns']);
        self::assertSame($answer['rows'], $renamed['rows']);
    }

    public function testQueriesNeedTheSameSalesPermission(): void
    {
        $this->_objectManager->get(Builder::class)->getAcl()->deny(
            $this->_auth->getUser()->getRoles(), 'Magento_Sales::actions_view'
        );
        $answer = $this->ask(['report_mode' => 'query', 'query' => 'FROM sales SHOW orders SINCE today'], [], 'sales');
        self::assertSame(403, $this->getResponse()->getHttpResponseCode());
        self::assertArrayNotHasKey('rows', $answer);
    }

    public function testAnInvalidQueryNeverShowsUnfilteredResults(): void
    {
        $answer = $this->ask(['report_mode' => 'query', 'query' => 'FROM sales SHOW product SINCE today'], [], 'sales');
        self::assertSame(422, $this->getResponse()->getHttpResponseCode());
        self::assertSame(['error'], array_keys($answer));
    }

    public function testOnlyRegisteredReportKindsAreAccepted(): void
    {
        $response = $this->ask([], [], 'flow.log');
        self::assertSame(400, $this->getResponse()->getHttpResponseCode());
        self::assertSame(['error'], array_keys($response));
    }

    public function testTheButtonReturnsOnlyScopedTotalsForBothPeriodsAndDoesNotSaveARun(): void
    {
        $resource = $this->_objectManager->get(ResourceConnection::class);
        $db = $resource->getConnection();
        $runs = $resource->getTableName('mageos_workflow_execution');
        $count = (int) $db->fetchOne("SELECT COUNT(*) FROM $runs");
        $store = $this->_objectManager->get(StoreManagerInterface::class)->getDefaultStoreView();
        $currency = $this->_objectManager->get(ScopeConfigInterface::class)->getValue('currency/options/base');
        foreach ([
            [(int) $store->getId(), '2024-06-08', 125],
            [(int) $store->getId(), '2024-06-02', 100],
            [0, '2024-06-08', 500],
        ] as $i => [$id, $date, $total]) {
            $db->insert($resource->getTableName('sales_order'), [
                'increment_id' => 'Preview-Sale-' . $i,
                'state' => 'processing',
                'status' => 'preview_sale',
                'store_id' => $id,
                'created_at' => $date . ' 12:00:00',
                'base_currency_code' => $currency,
                'global_currency_code' => $currency,
                'base_to_global_rate' => 1,
                'base_grand_total' => $total,
                'customer_email' => 'private-order@example.com',
            ]);
        }
        $this->assertArrayHasKey('salesPreview', $this->_objectManager->get(SalesConfig::class)->getConfig()['endpoints']);
        $answer = $this->ask([
            'period' => 'custom', 'from' => '2024-06-07', 'to' => '2024-06-12', 'comparison' => 'previous_period',
            'conditions' => json_encode(['conditions' => [
                ['attribute' => 'status', 'operator' => '==', 'value' => 'preview_sale'],
            ]], JSON_THROW_ON_ERROR),
        ], [(int) $store->getWebsiteId()]);
        $this->assertSame(200, $this->getResponse()->getHttpResponseCode());
        $this->assertSame(['currency', 'selected', 'comparison', 'change'], array_keys($answer));
        $this->assertSame('1', $answer['selected']['orders']);
        $this->assertSame('1', $answer['comparison']['orders']);
        $this->assertSame('25%', $answer['change']['percent']);
        $this->assertStringContainsString('no-store', $this->getResponse()->getHeader('Cache-Control')->getFieldValue());
        $this->assertStringNotContainsString('Preview-Sale-', (string) $this->getResponse()->getBody());
        $this->assertStringNotContainsString('private-order', (string) $this->getResponse()->getBody());
        $this->assertSame($count, (int) $db->fetchOne("SELECT COUNT(*) FROM $runs"));
    }

    /**
     * @dataProvider denied
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('denied')]
    public function testTheButtonAndTheRequestRequireTheSameAccess(string $permission): void
    {
        $this->_objectManager->get(Builder::class)->getAcl()->deny($this->_auth->getUser()->getRoles(), $permission);
        $this->assertSame([], $this->_objectManager->get(SalesConfig::class)->getConfig());
        $answer = $this->ask(['period' => 'yesterday']);
        $this->assertSame(403, $this->getResponse()->getHttpResponseCode());
        $this->assertArrayNotHasKey('selected', $answer);
    }

    /**
     * @return array<string,array{string}>
     */
    public static function denied(): array
    {
        return [
            'orders' => ['Magento_Sales::actions_view'],
            'edit' => ['MageOS_Workflows::manage'],
            'test' => ['MageOS_Workflows::dry_run'],
        ];
    }

    /**
     * @dataProvider invalidReports
     * @param array<string,mixed> $fields
     * @param mixed[] $websites
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidReports')]
    public function testInvalidSettingsNeverReturnABroaderReport(array $fields, array $websites, int $code): void
    {
        $response = $this->ask($fields, $websites);
        $this->assertSame($code, $this->getResponse()->getHttpResponseCode());
        $this->assertSame(['error'], array_keys($response));
    }

    /**
     * @return array<string,array{array<string,mixed>,mixed[],int}>
     */
    public static function invalidReports(): array
    {
        return [
            'website' => [[], [0], 400],
            'website type' => [[], ['1x'], 400],
            'unknown website' => [[], [200000], 400],
            'unexpected property' => [['action' => 'notify.email'], [], 400],
            'wrong shape' => [['conditions' => []], [], 400],
            'bad conditions' => [['conditions' => '{'], [], 422],
            'unresolved value' => [['from' => '{{ trigger.day }}'], [], 422],
            'invalid comparison' => [['comparison' => 'custom'], [], 422],
        ];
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

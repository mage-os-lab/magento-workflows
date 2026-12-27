<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Test\Integration\Controller\Adminhtml;

use Magento\Framework\Acl\Builder;
use Magento\Framework\Data\Form\FormKey;
use Magento\TestFramework\Bootstrap;
use Magento\TestFramework\TestCase\AbstractBackendController;
use MageOS\Workflows\Model\Connection\Connection;
use MageOS\Workflows\Model\Connection\ConnectionStore;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;
use MageOS\WorkflowsAdminUi\Block\Adminhtml\Connection\Index;

/**
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class ConnectionPageTest extends AbstractBackendController
{
    use WorkflowEngineTestTrait;

    /** @var string */
    protected $uri = 'backend/mageos_workflows/connection/index';

    /** @var string */
    protected $resource = 'MageOS_Workflows::secrets';

    public function testTheListAndAllSuggestionsShareOneReadEvenWhenManyNamesAreTaken(): void
    {
        $items = [new Connection('Parcel'), new Connection('123'), new Connection(str_repeat('A', 128))];
        for ($i = 2; $i <= 100; $i++) {
            $items[] = new Connection('PARCEL_' . $i);
        }
        $store = $this->createMock(ConnectionStore::class);
        $store->expects(self::once())->method('getList')->willReturn($items);
        $store->expects(self::never())->method('get');
        $store->expects(self::never())->method('getValue');
        $block = $this->om()->create(Index::class, ['connectionStore' => $store]);

        self::assertSame($items, $block->getConnections());
        self::assertSame('Parcel_101', $block->suggestName('Parcel'));
        self::assertSame('123_2', $block->suggestName('123'));
        self::assertSame('Connection', $block->suggestName('注文'));
        self::assertSame(str_repeat('A', 126) . '_2', $block->suggestName(str_repeat('A', 162)));
    }

    public function testManagersCanFindUsageWithoutReceivingTheSavedValue(): void
    {
        $value = $this->addConnectionInUse();
        $this->dispatch($this->uri);
        $page = (string) $this->getResponse()->getBody();
        self::assertStringContainsString('data-name="ParcelDesk"', $page);
        self::assertStringContainsString('data-usage="used"', $page);
        self::assertStringContainsString('1 workflow', $page);
        self::assertStringContainsString('Pickup reminder', $page);
        self::assertStringNotContainsString($value, $page);
    }

    public function testAConnectionManagerWithoutWorkflowAccessSeesOnlyTheUsageIndicator(): void
    {
        $this->addConnectionInUse();
        $this->connectionsOnly();
        $this->dispatch($this->uri);
        $page = (string) $this->getResponse()->getBody();
        self::assertStringContainsString('data-name="ParcelDesk"', $page);
        self::assertStringContainsString('data-usage="used"', $page);
        self::assertStringNotContainsString('Pickup reminder', $page);
    }

    public function testAConnectionThatGainedAWorkflowAsksForConfirmationWithinTheSamePermissions(): void
    {
        $this->addConnectionInUse();
        $this->connectionsOnly();
        $this->getRequest()->setMethod('POST')->setPostValue([
            'form_key' => $this->om()->get(FormKey::class)->getFormKey(),
            'name' => 'ParcelDesk',
        ]);
        $this->dispatch('backend/mageos_workflows/connection/delete');
        self::assertSame(409, $this->getResponse()->getHttpResponseCode());
        $response = json_decode((string) $this->getResponse()->getBody(), true);
        self::assertSame([], $response['workflows']);
        self::assertStringNotContainsString('Pickup reminder', $response['error']);
        self::assertNotNull($this->om()->get(ConnectionStore::class)->get('ParcelDesk'));
    }

    private function addConnectionInUse(): string
    {
        $value = bin2hex(random_bytes(16));
        $this->om()->get(ConnectionStore::class)->save('ParcelDesk', Connection::TYPE_KEY, $value);
        $this->insertWorkflowRow([
            'name' => 'Pickup reminder',
            'definition' => json_encode(['trigger_config' => ['connection' => 'ParcelDesk']], JSON_THROW_ON_ERROR),
        ]);
        return $value;
    }

    private function connectionsOnly(): void
    {
        $acl = $this->om()->get(Builder::class)->getAcl();
        foreach (['view', 'manage'] as $permission) {
            $acl->deny(Bootstrap::ADMIN_ROLE_ID, 'MageOS_Workflows::' . $permission);
        }
    }
}

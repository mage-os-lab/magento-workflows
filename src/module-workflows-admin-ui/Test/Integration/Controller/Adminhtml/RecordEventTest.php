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
use Magento\Sales\Model\Order;
use Magento\TestFramework\TestCase\AbstractBackendController;
use MageOS\WorkflowsAdminUi\Model\Editor\RecordingConfig;
use MageOS\WorkflowsTriggersCore\Model\EventRecorder;

/**
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class RecordEventTest extends AbstractBackendController
{
    /** @var string */
    protected $uri = 'backend/mageos_workflows/data/recordEvent';

    /** @var string */
    protected $resource = 'MageOS_Workflows::dry_run';

    /** @var string */
    protected $httpMethod = 'POST';

    private const EVENT = 'sales.order.created';

    /**
     * @magentoDataFixture Magento/Sales/_files/order.php
     * @magentoDataFixture MageOS_WorkflowsAdminUi::Test/Integration/_files/execution_seeded.php
     */
    public function testAclHasAccess()
    {
        $config = $this->_objectManager->get(RecordingConfig::class)->getConfig();
        self::assertContains(self::EVENT, $config['grants']['recordEvents']);
        self::assertNotContains('sales.invoice.unpaid', $config['grants']['recordEvents']);
        $order = $this->_objectManager->create(Order::class)->loadByIncrementId('100000001');
        $id = $this->requestSample('start')['id'];
        self::assertSame(['state' => 'waiting'], $this->requestSample('check', $id));
        $this->_objectManager->get(EventRecorder::class)->capture(self::EVENT, [
            'entity_id' => $order->getId(), 'grand_total' => '59.00', 'customer_email' => 'secret@example.org',
        ]);
        $answer = $this->requestSample('check', $id);
        self::assertSame('ready', $answer['state']);
        self::assertSame((int) $order->getId(), $answer['record']['id']);
        self::assertStringContainsString('100000001', $answer['record']['label']);
        self::assertSame(['grand_total' => '59.00'], $answer['values']);
        self::assertSame(['state' => 'stopped'], $this->requestSample('check', $id));
    }

    /**
     * @magentoDataFixture MageOS_WorkflowsAdminUi::Test/Integration/_files/execution_seeded.php
     */
    public function testAChangedTriggerOrWebsiteCannotStartRecordingAndADeletedRecordCannotBeCollected(): void
    {
        $this->requestSample('start', '', ['trigger_ref' => 'sales.order.paid'], 400);
        $this->requestSample('start', '', ['websites' => '5'], 400);
        $id = $this->requestSample('start')['id'];
        $this->_objectManager->get(EventRecorder::class)->capture(self::EVENT, ['entity_id' => 999999]);
        $this->requestSample('check', $id, [], 400);
        self::assertSame(['state' => 'stopped'], $this->requestSample('check', $id));
        $id = $this->requestSample('start')['id'];
        self::assertSame(['state' => 'stopped'], $this->requestSample('cancel', $id));
        self::assertSame(['state' => 'stopped'], $this->requestSample('check', $id));
    }

    /**
     * @magentoDataFixture MageOS_WorkflowsAdminUi::Test/Integration/_files/execution_seeded.php
     */
    public function testTheCurrentOrderPermissionIsRequiredEvenAfterRecordingStarts(): void
    {
        $id = $this->requestSample('start')['id'];
        $this->_objectManager->get(Builder::class)->getAcl()
            ->deny($this->_auth->getUser()->getRoles(), 'Magento_Sales::actions_view');
        $this->requestSample('check', $id, [], 403);
        $this->requestSample('start', '', [], 403);
        $config = $this->_objectManager->get(RecordingConfig::class)->getConfig();
        self::assertNotContains(self::EVENT, $config['grants']['recordEvents'] ?? []);
    }

    /**
     * @param array<string, string> $changes
     * @return array<string, mixed>
     */
    private function requestSample(string $op, string $id = '', array $changes = [], int $status = 200): array
    {
        $resource = $this->_objectManager->get(ResourceConnection::class);
        $db = $resource->getConnection();
        $workflow = (int) $db->fetchOne($db->select()->from(
            $resource->getTableName('mageos_workflow'),
            ['workflow_id']
        )->where('name = ?', 'Execution seed workflow'));
        $this->getRequest()->setMethod('POST')->setPostValue($changes + [
            'form_key' => $this->_objectManager->get(FormKey::class)->getFormKey(),
            'workflow_id' => (string) $workflow,
            'trigger_ref' => self::EVENT,
            'entity_type' => 'sales_order',
            'operation' => $op,
            'recording_id' => $id,
            'user_id' => '900001',
        ]);
        $this->dispatch($this->uri);
        $body = (string) $this->getResponse()->getBody();
        self::assertSame($status, $this->getResponse()->getHttpResponseCode(), $body);
        return json_decode($body, true);
    }
}

<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Test\Integration\Controller\Adminhtml;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Model\Order;
use Magento\TestFramework\TestCase\AbstractBackendController;
use MageOS\WorkflowsAdminUi\Model\ResourceModel\TestLibrary;

/**
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class SavedTestsTest extends AbstractBackendController
{
    /** @var string */
    protected $uri = 'backend/mageos_workflows/data/savedTests';

    /** @var string */
    protected $resource = 'MageOS_Workflows::dry_run';

    /** @var string */
    protected $httpMethod = 'POST';

    /**
     * @magentoDataFixture MageOS_WorkflowsAdminUi::Test/Integration/_files/execution_seeded.php
     */
    public function testAclHasAccess()
    {
        $resource = $this->_objectManager->get(ResourceConnection::class);
        $db = $resource->getConnection();
        $workflow = (int) $db->fetchOne($db->select()->from(
            $resource->getTableName('mageos_workflow'),
            ['workflow_id']
        )->where('name = ?', 'Execution seed workflow'));
        $library = $this->_objectManager->get(TestLibrary::class);
        $user = (int) $this->_auth->getUser()->getId();
        $gone = $library->save($user, $workflow, 0, [
            'name' => 'Private label', 'scope' => ['sales_order', 'event', 'sales.order.created'],
            'record' => 99999999, 'values' => ['previous_status' => 'review'], 'cases' => null,
        ]);
        $other = $library->save($user, $workflow, 0, [
            'name' => 'Another event', 'scope' => ['sales_order', 'event', 'sales.order.updated'],
            'record' => 100, 'values' => [], 'cases' => null,
        ]);
        $this->getRequest()->setMethod('POST')->setPostValue([
            'form_key' => $this->_objectManager->get(FormKey::class)->getFormKey(),
            'workflow_id' => (string) $workflow,
            'trigger_type' => 'event',
            'trigger_ref' => 'sales.order.created',
            'entity_type' => 'sales_order',
            'operation' => 'list',
        ]);
        $this->dispatch($this->uri);
        self::assertSame(200, $this->getResponse()->getHttpResponseCode());
        $response = json_decode((string) $this->getResponse()->getBody(), true);
        self::assertSame([['id' => $other], ['id' => $gone]], $response['items']);
    }

    /**
     * @magentoDataFixture MageOS_WorkflowsAdminUi::Test/Integration/_files/execution_seeded.php
     */
    public function testTheLimitAppliesPerOwnerAndUpdatesDoNotConsumeAnotherSlot(): void
    {
        $resource = $this->_objectManager->get(ResourceConnection::class);
        $db = $resource->getConnection();
        $workflow = (int) $db->fetchOne($db->select()->from(
            $resource->getTableName('mageos_workflow'),
            ['workflow_id']
        )->where('name = ?', 'Execution seed workflow'));
        $library = $this->_objectManager->get(TestLibrary::class);
        $user = (int) $this->_auth->getUser()->getId();
        $id = 0;
        for ($i = 1; $i <= 12; $i++) {
            $id = $library->save($user, $workflow, 0, ['record' => $i]);
        }
        self::assertSame($id, $library->save($user, $workflow, $id, ['record' => 100]));
        self::assertCount(12, $library->all($user, $workflow));
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('12 tests');
        $library->save($user, $workflow, 0, ['record' => 101]);
    }

    /**
     * @magentoDataFixture Magento/Sales/_files/order.php
     * @magentoDataFixture MageOS_WorkflowsAdminUi::Test/Integration/_files/execution_seeded.php
     */
    public function testTheOwnerCanReplaceAndDeleteTheirTestButNobodyCanReadTheOrderFromStorage(): void
    {
        $resource = $this->_objectManager->get(ResourceConnection::class);
        $db = $resource->getConnection();
        $order = $this->_objectManager->create(Order::class)->loadByIncrementId('100000001');
        $workflow = (int) $db->fetchOne($db->select()->from(
            $resource->getTableName('mageos_workflow'),
            ['workflow_id']
        )->where('name = ?', 'Execution seed workflow'));
        $this->getRequest()->setMethod('POST')->setPostValue([
            'form_key' => $this->_objectManager->get(FormKey::class)->getFormKey(),
            'workflow_id' => (string) $workflow,
            'trigger_type' => 'event',
            'trigger_ref' => 'sales.order.created',
            'entity_type' => 'sales_order',
            'operation' => 'save',
            'user_id' => '900001',
            'input' => json_encode([
                'name' => 'At the threshold',
                'record' => (int) $order->getId(),
                'values' => ['previous_status' => 'processing'],
                'payload' => ['never' => 'persisted'],
            ]),
        ]);
        $this->dispatch($this->uri);
        $answer = json_decode((string) $this->getResponse()->getBody(), true);
        self::assertSame(200, $this->getResponse()->getHttpResponseCode(), (string) $this->getResponse()->getBody());
        self::assertSame('At the threshold', $answer['items'][0]['name']);
        self::assertSame((int) $order->getId(), $answer['items'][0]['record']['id']);
        self::assertStringContainsString('100000001', $answer['items'][0]['record']['label']);
        $id = $answer['id'];
        $test = $db->fetchRow($db->select()->from($resource->getTableName('mageos_workflow_test_case'))
            ->where('test_id = ?', $id));
        $owner = (int) $test['user_id'];
        self::assertNotSame(900001, $owner);
        self::assertStringNotContainsString('threshold', $test['test_input']);
        self::assertStringNotContainsString('processing', $test['test_input']);

        $library = $this->_objectManager->get(TestLibrary::class);
        $entry = $library->all($owner, $workflow)[$id];
        self::assertArrayNotHasKey('payload', $entry);
        self::assertArrayNotHasKey('label', $entry);
        self::assertSame([], $library->all(900001, $workflow));
        self::assertSame([], $library->all($owner, $workflow + 1));
        $library->delete(900001, $workflow, $id);
        $library->save($owner, $workflow, $id, ['name' => 'Processing'] + $entry);
        self::assertSame('Processing', $library->all($owner, $workflow)[$id]['name']);
        $library->delete($owner, $workflow, $id);
        self::assertSame([], $library->all($owner, $workflow));

        $this->expectException(LocalizedException::class);
        $library->save($owner, $workflow, $id, $entry);
    }
}

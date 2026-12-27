<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);


namespace MageOS\WorkflowsAi\Test\Integration;

use Magento\Framework\Acl\Builder;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Module\Manager;
use Magento\TestFramework\TestCase\AbstractBackendController;
use MageOS\Workflows\Model\Validation\Check\CompletenessCheck;
use MageOS\WorkflowsAi\Model\Draft\Instructions;
use MageOS\WorkflowsAi\Model\Provider;
use MageOS\WorkflowsAi\Test\Unit\Stub\ProviderStub;

/**
 * Ask for a single list without giving the model an admin address or any orders.
 *
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class DigestDraftTest extends AbstractBackendController
{
    /** @var string */
    protected $uri = 'backend/mageos_workflows_ai/workflow/draft';

    /** @var string */
    protected $resource = 'MageOS_Workflows::manage';

    /** @var string */
    protected $httpMethod = 'POST';

    public function testCorrectsAnUnknownFieldAndLeavesTheRecipientOpen(): void
    {
        $modules = $this->_objectManager->get(Manager::class);
        foreach (['MageOS_WorkflowsSales', 'MageOS_WorkflowsScheduler', 'MageOS_WorkflowsActionsCore'] as $module) {
            if (!$modules->isEnabled($module)) {
                self::markTestSkipped($module . ' is not installed.');
            }
        }
        $reply = $this->reply();
        $provider = new ProviderStub([str_replace('awaiting_first_shipment', 'shipment_count', $reply), $reply]);
        $this->_objectManager->addSharedInstance($provider, Provider::class);
        $this->getRequest()->setMethod('POST')->setPostValue([
            'form_key' => $this->_objectManager->get(FormKey::class)->getFormKey(),
            'prompt' => 'At 8 am daily, email me orders still awaiting a first shipment after two days. Skip empty lists.',
        ]);
        $this->dispatch($this->uri);
        $answer = json_decode((string) $this->getResponse()->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($answer['ok'], $answer['error'] ?? '');
        self::assertCount(2, $provider->requests);
        self::assertStringContainsString('record.awaiting_first_shipment', $provider->requests[0]['instructions']);
        self::assertStringContainsString('awaiting_first_shipment', $provider->requests[1]['messages'][2]['text']);
        self::assertStringNotContainsString(
            (string) $this->_auth->getUser()->getEmail(),
            (string) json_encode($provider->requests)
        );

        $workflow = $answer['workflow'];
        self::assertSame('none', $workflow['entity_type']);
        self::assertSame('schedule', $workflow['trigger_type']);
        $steps = json_decode($workflow['definition'], true)['steps'];
        self::assertSame(['orders', 'found', 'email'], array_keys($steps));
        $filters = json_decode($steps['orders']['config']['conditions'], true)['conditions'];
        self::assertSame(['awaiting_first_shipment', 'created_at'], array_column($filters, 'attribute'));
        self::assertSame(['1', '-2 days'], array_column($filters, 'value'));
        self::assertSame('email', $steps['found']['on_true']);
        self::assertNull($steps['found']['on_false']);
        self::assertArrayNotHasKey('to', $steps['email']['config']);
        self::assertContains(CompletenessCheck::CODE_STEP_INCOMPLETE, array_column($answer['messages'], 'code'));
        self::assertSame([], $answer['open_points']);
        self::assertSame(['Who should get the email?'], $answer['setup_notes']);
    }

    public function testOrderSearchExampleRequiresPermissionToReadOrders(): void
    {
        $acl = $this->_objectManager->get(Builder::class)->getAcl();
        $acl->deny($this->_auth->getUser()->getRoles(), 'Magento_Sales::actions_view');
        $system = $this->_objectManager->get(Instructions::class)->forSystem();
        self::assertStringNotContainsString('## data.find_orders |', $system);
        self::assertStringNotContainsString('record.awaiting_first_shipment', $system);
    }

    private function reply(): string
    {
        return <<<'JSON'
{
  "name": "Orders waiting to ship",
  "open_points": ["Who should get the email?"],
  "trigger": {"type":"schedule","ref":{"rules":[{"every":"day","at":"08:00"}]},"record":"none"},
  "entry": "orders",
  "steps": {
    "orders": {"type":"action","action":"data.find_orders","config":{
      "conditions":{"match":"all","conditions":[
        {"field":"record.awaiting_first_shipment","op":"==","value":"1"},
        {"field":"record.created_at","op":"<=","value":"-2 days"}
      ]},"limit":1000,"direction":"asc","sort":"created_at"
    },"next":"found"},
    "found": {"type":"branch","conditions":{"field":"steps.orders.count","op":">","value":"0"},
        "on_true":"email","on_false":null},
    "email": {"type":"action","action":"notify.email","config":{
      "subject":"Orders to ship","body":"{{ steps.orders.items | table: \"increment_id: Order, created_at: Ordered\" }}"
    },"next":null}
  }
}
JSON;
    }
}

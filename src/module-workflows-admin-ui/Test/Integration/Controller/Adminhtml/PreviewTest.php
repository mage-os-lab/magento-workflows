<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Test\Integration\Controller\Adminhtml;

use Magento\Framework\Data\Form\FormKey;
use Magento\TestFramework\TestCase\AbstractBackendController;

/**
 * The button "Refresh the summary" of the form
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 */
class PreviewTest extends AbstractBackendController
{
    /**
     * @var string
     */
    protected $uri = 'backend/mageos_workflows/workflow/preview';

    /**
     * @var string
     */
    protected $resource = 'MageOS_Workflows::manage';

    /**
     * @var string
     */
    protected $httpMethod = 'POST';

    public function testPreviewDescribesAndChecksTheForm(): void
    {
        $this->getRequest()->setMethod('POST')->setPostValue([
            'form_key' => $this->_objectManager->get(FormKey::class)->getFormKey(),
            'trigger_type' => 'event',
            'trigger_ref' => 'sales.order.created',
            'entity_type' => 'sales_order',
            'definition' => json_encode([
                'schema' => 5,
                'entry' => 's1',
                'steps' => ['s1' => ['type' => 'action', 'action' => 'order.hold', 'config' => [], 'next' => 's2']],
            ]),
        ]);
        $this->dispatch($this->uri);

        $answer = json_decode((string) $this->getResponse()->getBody(), true);
        $this->assertSame(['plain_language', 'messages'], array_keys($answer));
        $this->assertSame('error', $answer['messages'][0]['severity']);
        $this->assertStringContainsString('s2', $answer['messages'][0]['message']);
    }
}

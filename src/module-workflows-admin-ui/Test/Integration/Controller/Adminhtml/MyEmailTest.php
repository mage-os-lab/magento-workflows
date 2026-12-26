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
use MageOS\WorkflowsAdminUi\Model\Editor\EmailConfig;

/**
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class MyEmailTest extends AbstractBackendController
{
    /** @var string */
    protected $uri = 'backend/mageos_workflows/data/myEmail';

    /** @var string */
    protected $resource = 'MageOS_Workflows::manage';

    /** @var string */
    protected $httpMethod = 'POST';

    public function testTheEditorAsksSeparatelyForTheSignedInAddress(): void
    {
        $config = $this->_objectManager->get(EmailConfig::class)->getConfig();
        $email = (string) $this->_auth->getUser()->getEmail();
        self::assertArrayHasKey('myEmail', $config['endpoints']);
        self::assertStringNotContainsString($email, (string) json_encode($config));
        $this->ask();
        self::assertSame(['email' => $email], json_decode($this->getResponse()->getBody(), true));
        self::assertStringContainsString('no-store', $this->getResponse()->getHeader('Cache-Control')->getFieldValue());
    }

    public function testNotificationPermissionIsRequiredAsWell(): void
    {
        $this->_objectManager->get(Builder::class)->getAcl()
            ->deny($this->_auth->getUser()->getRoles(), 'MageOS_Workflows::action_notify');
        $config = $this->_objectManager->get(EmailConfig::class)->getConfig();
        self::assertArrayNotHasKey('myEmail', $config['endpoints']);
        $this->ask();
        self::assertSame(403, $this->getResponse()->getHttpResponseCode());
    }

    private function ask(): void
    {
        $this->getRequest()->setMethod('POST')->setPostValue([
            'form_key' => $this->_objectManager->get(FormKey::class)->getFormKey(),
            'user_id' => 99999,
            'email' => 'somebody@example.com',
        ]);
        $this->dispatch($this->uri);
    }
}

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
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Connection\ConnectionStore;

/**
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class ActionSetupTest extends AbstractBackendController
{
    /** @var string */
    protected $uri = 'backend/mageos_workflows/data/actionSetup';

    /** @var string */
    protected $resource = 'MageOS_Workflows::manage';

    /** @var string */
    protected $httpMethod = 'POST';

    public function testTheStepLinksToSetupWithoutReadingAnyAccountDetails(): void
    {
        $this->requireSlack();
        $this->_objectManager->get(ConnectionStore::class)->save('OtherService', 'other', 'fixture');
        $answer = $this->ask('notify.slack');
        self::assertSame(200, $this->getResponse()->getHttpResponseCode());
        self::assertStringContainsString('Slack workspace', $answer['missing']['text']);
        self::assertStringContainsString('/mageos_workflows/connection/index/', $answer['missing']['url']);
        self::assertStringNotContainsString('OtherService', (string) $this->getResponse()->getBody());
        self::assertStringContainsString('no-store', $this->getResponse()->getHeader('Cache-Control')->getFieldValue());
    }

    public function testSavedSettingsReturnNoAccountDetailsAndNeedNoServiceCall(): void
    {
        $this->requireSlack();
        $this->_objectManager->get(ConnectionStore::class)->save('Sales', 'slack', 'fixture', ['label' => 'Internal']);
        self::assertSame(['missing' => null], $this->ask('notify.slack'));
    }

    public function testAWorkflowManagerWithoutConnectionsAccessGetsAdviceAndNoLink(): void
    {
        $this->requireSlack();
        $this->deny('MageOS_Workflows::secrets');
        $answer = $this->ask('notify.slack');
        self::assertStringContainsString('Ask your administrator', $answer['missing']['text']);
        self::assertSame('', $answer['missing']['url']);
    }

    public function testSomeoneWhoCannotUseTheStepGetsNoSetupInformation(): void
    {
        $this->requireSlack();
        $this->deny('MageOS_Workflows::action_notify');
        self::assertArrayNotHasKey('missing', $this->ask('notify.slack'));
        self::assertSame(404, $this->getResponse()->getHttpResponseCode());
    }

    public function testViewAccessIsRequired(): void
    {
        $this->deny('MageOS_Workflows::view');
        self::assertArrayNotHasKey('missing', $this->ask('notify.slack'));
        self::assertSame(403, $this->getResponse()->getHttpResponseCode());
    }

    public function testUnknownStepsDoNotAppearToHaveBeenSetUp(): void
    {
        self::assertArrayNotHasKey('missing', $this->ask('missing.action'));
        self::assertSame(404, $this->getResponse()->getHttpResponseCode());
    }

    public function testAStepNameMustBeText(): void
    {
        self::assertArrayNotHasKey('missing', $this->ask(['notify.slack']));
        self::assertSame(400, $this->getResponse()->getHttpResponseCode());
    }

    private function requireSlack(): void
    {
        if (!$this->_objectManager->get(ActionPool::class)->has('notify.slack')) {
            self::markTestSkipped('Needs the package for Slack');
        }
    }

    private function deny(string $permission): void
    {
        $this->_objectManager->get(Builder::class)->getAcl()
            ->deny($this->_auth->getUser()->getRoles(), $permission);
    }

    /**
     * @param string|string[] $step
     * @return array<string, mixed>
     */
    private function ask(string|array $step): array
    {
        $this->getRequest()->setMethod('POST')->setPostValue([
            'form_key' => $this->_objectManager->get(FormKey::class)->getFormKey(),
            'step' => $step,
        ]);
        $this->dispatch($this->uri);
        return (array) json_decode((string) $this->getResponse()->getBody(), true);
    }
}

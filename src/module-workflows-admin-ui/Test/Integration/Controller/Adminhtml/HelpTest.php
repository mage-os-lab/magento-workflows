<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Test\Integration\Controller\Adminhtml;

use Magento\Framework\Acl\Builder;
use Magento\TestFramework\Bootstrap;
use Magento\TestFramework\TestCase\AbstractBackendController;

/**
 * "How workflows work" names the numbers of this shop
 *
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 */
class HelpTest extends AbstractBackendController
{
    /**
     * @var string
     */
    protected $uri = 'backend/mageos_workflows/help/index';

    /**
     * @var string
     */
    protected $resource = 'MageOS_Workflows::workflows';

    /**
     * @magentoConfigFixture default/mageos_workflows/retention/days 30
     * @magentoConfigFixture default/mageos_workflows/guards/circuit_breaker_threshold 4
     */
    public function testAnswersWithTheSettingsOfTheShop(): void
    {
        $this->dispatch($this->uri);
        $body = $this->getResponse()->getBody();

        self::assertStringContainsString('after 5, 30 and 120 minutes', $body);
        self::assertStringContainsString('After 4 failed runs in a row', $body);
        self::assertStringContainsString('They are deleted after 30 days.', $body);
    }

    public function testAReaderCanTryTheExampleWithoutOpeningTheEditor(): void
    {
        $this->_objectManager->get(Builder::class)->getAcl()
            ->deny(Bootstrap::ADMIN_ROLE_ID, 'MageOS_Workflows::manage');
        $this->dispatch($this->uri);
        $body = $this->getResponse()->getBody();
        self::assertStringContainsString('See a workflow in action', $body);
        self::assertStringContainsString('data-guide-play', $body);
        self::assertStringNotContainsString('class="wf-guide__primary"', $body);
        self::assertStringNotContainsString('Set up this example', $body);
    }

    public function testTheExampleIsAnIllustrationAndTheQuestionsWorkWithoutJavascript(): void
    {
        $this->dispatch($this->uri);
        $body = $this->getResponse()->getBody();

        self::assertStringContainsString('Start from a template', $body);
        self::assertStringContainsString('mageos_workflows/template/index', $body);
        self::assertStringContainsString('MageOS_WorkflowsAdminUi/js/help', $body);
        foreach (['order', 'condition', 'hold'] as $image) {
            self::assertStringContainsString('/images/guide/' . $image . '.webp', $body);
        }
        foreach (['start', 'manage', 'fix', 'more'] as $topic) {
            self::assertStringContainsString('href="#wf-topic-' . $topic . '"', $body);
            self::assertStringContainsString('id="wf-topic-' . $topic . '"', $body);
        }
        self::assertStringContainsString('<summary>', $body);
        self::assertStringContainsString('What starts a workflow?', $body);
    }
}

<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsNewsletter\Test\Integration\Controller;

use Magento\Framework\App\ResponseInterface;
use Magento\Newsletter\Model\Subscriber;
use Magento\TestFramework\TestCase\AbstractController;

/**
 * What the unsubscribe button of a mail app does
 *
 * @magentoAppArea frontend
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class UnsubscribeTest extends AbstractController
{
    private const ONE_CLICK = ['List-Unsubscribe' => 'One-Click'];

    private Subscriber $subscriber;

    protected function setUp(): void
    {
        parent::setUp();
        $this->subscriber = $this->_objectManager->create(Subscriber::class)->setData([
            'subscriber_email' => 'guest@example.com',
            'customer_id' => 0,
            'store_id' => 1,
            'subscriber_status' => Subscriber::STATUS_SUBSCRIBED,
            'subscriber_confirm_code' => 'secretcode',
        ])->save();
    }

    public function testAMailProviderUnsubscribesWithoutAFormKey(): void
    {
        $this->open('secretcode', self::ONE_CLICK);
        $this->assertSame(200, $this->getResponse()->getHttpResponseCode());
        $this->assertSame(Subscriber::STATUS_UNSUBSCRIBED, $this->getStatus());

        // Providers may send it again
        $this->open('secretcode', self::ONE_CLICK);
        $this->assertSame(200, $this->getResponse()->getHttpResponseCode());
    }

    public function testOtherRequestsChangeNothing(): void
    {
        $requests = [
            'wrong code' => ['wrong', self::ONE_CLICK],
            'no code' => ['', self::ONE_CLICK],
            'not from a mail provider' => ['secretcode', []],
        ];
        foreach ($requests as $case => [$code, $post]) {
            $this->open($code, $post);
            $this->assertSame(400, $this->getResponse()->getHttpResponseCode(), $case);
            $this->assertSame(Subscriber::STATUS_SUBSCRIBED, $this->getStatus(), $case);
        }
    }

    public function testASubscriberWithoutACodeCannotBeUnsubscribedByAnybody(): void
    {
        $this->subscriber->setSubscriberConfirmCode('')->save();
        $this->open('', self::ONE_CLICK);
        $this->assertSame(400, $this->getResponse()->getHttpResponseCode());
        $this->assertSame(Subscriber::STATUS_SUBSCRIBED, $this->getStatus());
    }

    public function testABrowserGetsMagentosOwnLink(): void
    {
        $this->open('secretcode');
        $this->assertRedirect($this->stringContains(
            '/newsletter/subscriber/unsubscribe/id/' . $this->subscriber->getId() . '/code/secretcode'
        ));
        $this->assertSame(Subscriber::STATUS_SUBSCRIBED, $this->getStatus());
    }

    /**
     * @param string $code
     * @param array<string, string>|null $post
     */
    private function open(string $code, ?array $post = null): void
    {
        // One test can send several requests
        $this->resetRequest();
        $this->_response = null;
        $this->_objectManager->removeSharedInstance(ResponseInterface::class);
        if ($post !== null) {
            $this->getRequest()->setMethod('POST');
            $this->getRequest()->setPostValue($post);
        }
        $this->dispatch(
            'workflows_newsletter/unsubscribe/index/id/' . $this->subscriber->getId()
            . ($code === '' ? '' : '/code/' . $code)
        );
    }

    private function getStatus(): int
    {
        return (int) $this->_objectManager->create(Subscriber::class)
            ->load($this->subscriber->getId())->getSubscriberStatus();
    }
}

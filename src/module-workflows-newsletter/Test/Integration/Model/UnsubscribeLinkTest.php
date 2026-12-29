<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsNewsletter\Test\Integration\Model;

use Magento\Framework\ObjectManagerInterface;
use Magento\Newsletter\Model\Subscriber;
use Magento\Framework\App\Config\MutableScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Rule\HydrationProviderInterface;
use MageOS\Workflows\Model\Variable\VariableCatalog;
use MageOS\WorkflowsNewsletter\Model\Rule\Hydrator\NewsletterStatusAggregateProvider;
use PHPUnit\Framework\TestCase;

/**
 * @magentoAppArea crontab
 * @magentoDbIsolation enabled
 * @magentoDataFixture Magento/Customer/_files/two_customers.php
 */
class UnsubscribeLinkTest extends TestCase
{
    private ObjectManagerInterface $objectManager;

    protected function setUp(): void
    {
        $this->objectManager = Bootstrap::getObjectManager();
    }

    public function testOnlyThoseWhoGetTheNewsletterHaveALink(): void
    {
        $this->assertNull($this->getLink('customer', 1));
        $subscriber = $this->subscribe('customer@example.com', 1, Subscriber::STATUS_NOT_ACTIVE);
        $this->assertNull($this->getLink('customer', 1));
        $this->assertNull($this->getLink('newsletter_subscriber', (int) $subscriber->getId()));

        $subscriber->setSubscriberStatus(Subscriber::STATUS_SUBSCRIBED)->save();
        $link = $this->getLink('customer', 1);
        $this->assertStringContainsString(
            '/newsletter/subscriber/unsubscribe/id/' . $subscriber->getId() . '/code/secretcode',
            $link
        );
        $this->assertSame($link, $this->getLink('newsletter_subscriber', (int) $subscriber->getId()));

        $subscriber->setSubscriberConfirmCode('')->save();
        $this->assertNull($this->getLink('customer', 1), 'Without its code the link does nothing');
    }

    /**
     * @magentoConfigFixture current_store web/secure/base_url https://shop.test/
     * @magentoConfigFixture current_store web/secure/base_link_url https://shop.test/
     */
    public function testMailProvidersNeedHttps(): void
    {
        $subscriber = $this->subscribe('guest@example.com', 0, Subscriber::STATUS_SUBSCRIBED);
        $this->assertNull($this->getOneClick('guest@example.com'));

        $this->objectManager->get(MutableScopeConfigInterface::class)
            ->setValue('web/secure/use_in_frontend', '1', ScopeInterface::SCOPE_STORE, 'default');
        $this->objectManager->get(StoreManagerInterface::class)->reinitStores();
        $url = (string) $this->getOneClick('guest@example.com');
        $this->assertStringStartsWith('https://shop.test/', $url);
        $this->assertStringEndsWith(
            'workflows_newsletter/unsubscribe/index/id/' . $subscriber->getId() . '/code/secretcode/',
            $url
        );

        $subscriber->setSubscriberStatus(Subscriber::STATUS_UNSUBSCRIBED)->save();
        $this->assertNull($this->getOneClick('guest@example.com'));
    }

    public function testGetCustomersKnowsWhoGetsTheNewsletter(): void
    {
        $this->assertSame([], $this->find('1'));
        $this->assertCount(2, $this->find('0'));

        // Subscribed before there was an account, with other letters
        $subscriber = $this->subscribe('Customer_Two@example.com', 0, Subscriber::STATUS_SUBSCRIBED);
        $this->subscribe('customer@example.com', 1, Subscriber::STATUS_UNSUBSCRIBED);
        $found = $this->find('1');
        $this->assertSame(['customer_two@example.com'], array_column($found, 'email'));
        $this->assertStringContainsString('/id/' . $subscriber->getId() . '/code/', $found[0]['unsubscribe_url']);
        $this->assertSame(['customer@example.com'], array_column($this->find('0'), 'email'));
        $this->assertNull($this->find('0')[0]['unsubscribe_url'] ?? null);
    }

    public function testTheEditorOffersIt(): void
    {
        $values = $this->objectManager->get(VariableCatalog::class);
        foreach (['customer' => 'customer.created', 'newsletter_subscriber' => 'newsletter.subscription_changed'] as $type => $event) {
            $labels = array_column($values->getVariables('event', $event, $type), 'label', 'path');
            $this->assertSame('Unsubscribe link', $labels['trigger.unsubscribe_url']);
        }
        $fields = $this->objectManager->get(ActionPool::class)->get('data.find_customers')->getRecordFields();
        $this->assertSame('Unsubscribe link', $fields['unsubscribe_url']);
    }

    private function getOneClick(string $email): ?string
    {
        return $this->objectManager->get(NewsletterStatusAggregateProvider::class)
            ->getGuestAggregates($email, 1)['unsubscribe_one_click_url'];
    }

    private function getLink(string $entityType, int $id): ?string
    {
        return $this->objectManager->get(HydrationProviderInterface::class)
            ->getEntity($entityType, $id, true)->getData('unsubscribe_url');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function find(string $isSubscribed): array
    {
        $source = $this->objectManager->get(ActionPool::class)->get('data.find_customers')->getSource();

        return $this->objectManager->get(\MageOS\Workflows\Model\Search\RecordSearch::class)->find(
            $source,
            (string) json_encode(['type' => 'search.group', 'aggregator' => 'all', 'value' => '1', 'conditions' => [[
                'type' => 'search.field', 'attribute' => 'is_newsletter_subscribed', 'operator' => '==',
                'value' => $isSubscribed,
            ]]])
        );
    }

    private function subscribe(string $email, int $customerId, int $status): Subscriber
    {
        return $this->objectManager->create(Subscriber::class)->setData([
            'subscriber_email' => $email, 'customer_id' => $customerId, 'store_id' => 1, 'subscriber_status' => $status,
            'subscriber_confirm_code' => 'secretcode',
        ])->save();
    }
}

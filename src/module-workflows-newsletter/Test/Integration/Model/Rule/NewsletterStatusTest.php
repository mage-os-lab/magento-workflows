<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsNewsletter\Test\Integration\Model\Rule;

use Magento\Framework\App\ResourceConnection;
use Magento\Newsletter\Model\Subscriber;
use Magento\Store\Model\StoreManagerInterface;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Workflows\Model\Rule\AggregateProviderPool;
use PHPUnit\Framework\TestCase;

/**
 * @magentoDbIsolation disabled
 * @magentoAppIsolation enabled
 * @magentoDataFixture Magento/Store/_files/second_website_with_two_stores.php
 * @magentoDataFixture Magento/Customer/_files/customer.php
 */
class NewsletterStatusTest extends TestCase
{
    private const CUSTOMER_ID = 1;

    protected function tearDown(): void
    {
        $this->connection()->delete($this->table('newsletter_subscriber'));
    }

    /**
     * The queue works in the default store, the editor in the admin. Neither is where the customer shops.
     */
    public function testReadsTheSubscriptionOfTheCustomersWebsite(): void
    {
        $storeManager = Bootstrap::getObjectManager()->get(StoreManagerInterface::class);
        $store = $storeManager->getStore('fixture_second_store');
        $this->connection()->update(
            $this->table('customer_entity'),
            ['website_id' => $store->getWebsiteId(), 'store_id' => $store->getId()],
            ['entity_id = ?' => self::CUSTOMER_ID]
        );
        $this->subscribe((int) $store->getId(), Subscriber::STATUS_SUBSCRIBED);

        foreach (['default', 'admin'] as $current) {
            $storeManager->setCurrentStore($current);
            $this->assertSame(
                ['newsletter_status' => Subscriber::STATUS_SUBSCRIBED, 'is_newsletter_subscribed' => true],
                $this->read(),
                $current
            );
        }
    }

    public function testCustomerWithoutSubscription(): void
    {
        $this->assertSame(['is_newsletter_subscribed' => false], $this->read());
    }

    public function testCustomerWhoEndedTheSubscription(): void
    {
        $this->subscribe(1, Subscriber::STATUS_UNSUBSCRIBED);

        $this->assertSame(
            ['newsletter_status' => Subscriber::STATUS_UNSUBSCRIBED, 'is_newsletter_subscribed' => false],
            $this->read()
        );
    }

    /**
     * Somebody who orders without an account can get the newsletter, too
     *
     * @magentoDataFixture Magento/Customer/_files/customer.php
     */
    public function testAGuestIsKnownByTheEmailAddressOnTheWebsiteOfTheOrder(): void
    {
        $this->connection()->insert($this->table('newsletter_subscriber'), [
            'store_id' => 1,
            'subscriber_email' => 'guest@example.com',
            'subscriber_status' => Subscriber::STATUS_SUBSCRIBED,
        ]);
        $read = static fn (string $email, int $storeId): bool => Bootstrap::getObjectManager()
            ->get(AggregateProviderPool::class)
            ->getGuestAggregates('customer', $email, $storeId)['is_newsletter_subscribed'];

        $this->assertTrue($read('guest@example.com', 1));
        $this->assertFalse($read('guest@example.com', 0), 'The admin is another website');
        $this->assertFalse($read('other@example.com', 1));
    }

    /**
     * @return array<string, mixed>
     */
    private function read(): array
    {
        return array_intersect_key(
            Bootstrap::getObjectManager()->get(AggregateProviderPool::class)
                ->getAggregates('customer', self::CUSTOMER_ID),
            ['newsletter_status' => true, 'is_newsletter_subscribed' => true]
        );
    }

    private function subscribe(int $storeId, int $status): void
    {
        $this->connection()->insert($this->table('newsletter_subscriber'), [
            'store_id' => $storeId,
            'customer_id' => self::CUSTOMER_ID,
            'subscriber_email' => 'customer@example.com',
            'subscriber_status' => $status,
        ]);
    }

    private function table(string $name): string
    {
        return Bootstrap::getObjectManager()->get(ResourceConnection::class)->getTableName($name);
    }

    private function connection(): \Magento\Framework\DB\Adapter\AdapterInterface
    {
        return Bootstrap::getObjectManager()->get(ResourceConnection::class)->getConnection();
    }
}

<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsGiftCard\Test\Integration;

use Magento\Catalog\Test\Fixture\Product as ProductFixture;
use Magento\Checkout\Test\Fixture\SetBillingAddress;
use Magento\Checkout\Test\Fixture\SetDeliveryMethod;
use Magento\Checkout\Test\Fixture\SetGuestEmail;
use Magento\Checkout\Test\Fixture\SetPaymentMethod;
use Magento\Checkout\Test\Fixture\SetShippingAddress;
use Magento\Customer\Api\AccountManagementInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Quote\Api\CartManagementInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Test\Fixture\AddProductToCart;
use Magento\Quote\Test\Fixture\GuestCart;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\TestFramework\Fixture\DataFixture;
use Magento\TestFramework\Fixture\DataFixtureStorageManager;
use MageOS\GiftCard\Model\CartGiftCards;
use MageOS\GiftCard\Model\GiftCards;
use MageOS\WorkflowsTriggersCore\Test\Integration\RunsWorkflows;
use PHPUnit\Framework\TestCase;

/**
 * Gift cards that are issued and spent
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class GiftCardTest extends TestCase
{
    use RunsWorkflows;

    protected function setUp(): void
    {
        $this->needsModule('MageOS_GiftCard');
        $this->holdQueue();
    }

    #[DataFixture(ProductFixture::class, ['price' => 10], as: 'product')]
    #[DataFixture(GuestCart::class, as: 'cart')]
    #[DataFixture(AddProductToCart::class, ['cart_id' => '$cart.id$', 'product_id' => '$product.id$', 'qty' => 2])]
    #[DataFixture(SetBillingAddress::class, ['cart_id' => '$cart.id$'])]
    #[DataFixture(SetShippingAddress::class, ['cart_id' => '$cart.id$'])]
    #[DataFixture(SetGuestEmail::class, ['cart_id' => '$cart.id$', 'email' => 'guest@example.com'])]
    #[DataFixture(SetDeliveryMethod::class, ['cart_id' => '$cart.id$'])]
    #[DataFixture(SetPaymentMethod::class, ['cart_id' => '$cart.id$'])]
    public function testAnOrderThatIsPaidWithACardStartsTheWorkflow(): void
    {
        $id = $this->workflow('gift_card.redeemed', 'gift_card', [
            ['flow.log', ['message' => '{{ trigger.redemption.amount }} of {{ trigger.initial_balance }}']],
        ]);
        $cards = $this->om()->get(GiftCards::class);
        $code = $cards->create(50, ['store_id' => 1]);
        $cartId = (int) DataFixtureStorageManager::getStorage()->get('cart')->getId();
        $cart = $this->om()->get(CartRepositoryInterface::class)->getActive($cartId);
        $this->om()->get(CartGiftCards::class)->apply($cart, $code);
        $orderId = $this->om()->get(CartManagementInterface::class)->placeOrder($cartId);
        $this->work();

        $order = $this->om()->get(OrderRepositoryInterface::class)->get($orderId);
        $run = $this->onlyRun($id);
        self::assertSame('complete', $run['status'], $run['error']);
        self::assertSame($order->getIncrementId(), $run['trigger']['redemption']['order_number']);
        self::assertSame(50.0 - (float) $run['trigger']['redemption']['amount'], $cards->getBalance($code));
        self::assertStringNotContainsString($code, (string) json_encode($run));
    }

    /**
     * @magentoConfigFixture default/mageos_giftcard/workflows/max_amount 50
     */
    public function testTheStepIssuesACardUpToTheHighestAmount(): void
    {
        $created = $this->workflow('gift_card.created', 'gift_card', [
            ['flow.log', ['message' => '{{ trigger.balance }} for {{ trigger.holder_email }}']],
        ]);
        $issue = $this->workflow('customer.created', 'customer', [
            ['gift_card.issue', ['amount' => '40', 'recipient_email' => '{{ trigger.email }}', 'valid_days' => '30']],
        ]);
        $tooMuch = $this->workflow('customer.created', 'customer', [
            ['gift_card.issue', ['amount' => '51', 'recipient_email' => '{{ trigger.email }}']],
            ['customer.assign_group', ['group_id' => '2']],
        ]);
        $jane = $this->register('jane@example.com');
        $this->work();

        $run = $this->onlyRun($issue);
        self::assertSame('complete', $run['status'], $run['error']);
        self::assertSame('$40.00 for jane@example.com', $this->onlyRun($created)['output']['message']);
        $card = $this->db()->fetchRow(
            'SELECT * FROM ' . $this->table('mageos_giftcard') . ' ORDER BY giftcard_id DESC'
        );
        self::assertSame(
            [40.0, $jane, $run['output']['code_end']],
            [(float) $card['balance'], (int) $card['customer_id'], substr($card['code'], -4)]
        );
        self::assertStringNotContainsString($card['code'], (string) json_encode([$run, $this->runs($created)]));
        self::assertSame(['failed', ['failed']], $this->outcome($tooMuch));
        self::assertStringContainsString('more than the 50.00', $this->onlyRun($tooMuch)['error']);
    }

    private function register(string $email): int
    {
        $customer = $this->om()->create(CustomerInterface::class)
            ->setEmail($email)->setFirstname('Jane')->setLastname('Doe')->setStoreId(1)->setWebsiteId(1);
        return (int) $this->om()->get(AccountManagementInterface::class)->createAccount($customer)->getId();
    }
}

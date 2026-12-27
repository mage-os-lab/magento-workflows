<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Test\Integration\Controller;

use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product;
use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Model\Session as CustomerSession;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DataObject;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Stdlib\CookieManagerInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\SalesRule\Model\Rule;
use Magento\Store\Api\StoreRepositoryInterface;
use Magento\TestFramework\TestCase\AbstractController;
use Magento\Theme\Controller\Result\MessagePlugin;
use MageOS\WorkflowsSales\Model\Cart\CartLink;

/**
 * What happens when somebody opens the link to a cart in an email
 *
 * @magentoAppArea frontend
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class OpenCartTest extends AbstractController
{
    private const OWNER = 'customer@example.com';

    /**
     * @magentoDataFixture Magento/Customer/_files/customer.php
     */
    public function testAnotherDeviceGetsTheProductsAndNothingElse(): void
    {
        $this->product('bag');
        $source = $this->cart(['bag' => 2], self::OWNER);
        $before = $this->getRow($source);
        $this->open($source);

        $cart = $this->getCart();
        $this->assertNotSame($source, (int) $cart->getId());
        $this->assertSame(['bag' => 2], $this->getContent($cart));
        $row = $this->getRow((int) $cart->getId());
        foreach (['customer_id', 'customer_email', 'customer_firstname', 'customer_note', 'coupon_code'] as $field) {
            $this->assertEmpty($row[$field], $field);
        }
        $this->assertEmpty($cart->getShippingAddress()->getStreetLine(1));
        $this->assertEmpty($cart->getShippingAddress()->getLastname());
        $this->assertFalse($this->_objectManager->get(CustomerSession::class)->isLoggedIn());
        $this->assertSame($before, $this->getRow($source), 'The first cart stays as it is');
        $this->assertSame(['The products are in your cart.'], $this->takeMessages());
        $this->assertRedirect($this->stringEndsWith('/checkout/cart/'));
        $this->assertStringContainsString(
            'no-store',
            (string) $this->getResponse()->getHeader('Cache-Control')->getFieldValue()
        );

        // Again, for example because the email is opened twice
        $this->open($source);
        $this->assertSame(['bag' => 2], $this->getContent($this->getCart()));
        $this->assertSame([], $this->takeMessages());
    }

    public function testAnOwnCartIsKept(): void
    {
        $this->product('bag');
        $this->product('shoe');
        $source = $this->cart(['bag' => 2, 'shoe' => 1]);
        $own = $this->cart(['shoe' => 3]);
        $this->_objectManager->get(CheckoutSession::class)->setQuoteId($own);
        $this->open($source);

        $this->assertSame($own, (int) $this->getCart()->getId());
        $this->assertSame(['shoe' => 3, 'bag' => 2], $this->getContent($this->getCart()));
    }

    public function testOnTheSameDeviceItIsTheSameCart(): void
    {
        $this->product('bag');
        $source = $this->cart(['bag' => 2]);
        $this->_objectManager->get(CheckoutSession::class)->setQuoteId($source);
        $this->open($source);

        $this->assertSame($source, (int) $this->getCart()->getId());
        $this->assertSame(['bag' => 2], $this->getContent($this->getCart()));
        $this->assertSame([], $this->takeMessages());
    }

    /**
     * @magentoDataFixture Magento/Customer/_files/customer.php
     */
    public function testTheOwnerGetsTheirCart(): void
    {
        $this->product('bag');
        $source = $this->cart(['bag' => 2], self::OWNER);
        $this->signIn();
        $this->open($source);

        $this->assertSame($source, (int) $this->getCart()->getId());
        $this->assertSame(['bag' => 2], $this->getContent($this->getCart()));
    }

    /**
     * @magentoDataFixture Magento/Customer/_files/customer.php
     */
    public function testSigningInAfterwardsDoesntDoubleTheProducts(): void
    {
        $this->product('bag');
        $this->product('shoe');
        $source = $this->cart(['bag' => 2, 'shoe' => 1], self::OWNER);
        $this->open($source);
        $this->startNextPage();
        $cart = $this->getCart();
        foreach ($cart->getAllVisibleItems() as $item) {
            $item->setQty($item->getSku() === 'shoe' ? 3 : $item->getQty());
        }
        $this->_objectManager->get(CartRepositoryInterface::class)->save($cart->collectTotals());
        $this->signIn();
        $this->_objectManager->get(CheckoutSession::class)->loadCustomerQuote();

        $this->assertSame($source, (int) $this->getCart()->getId());
        $this->assertSame(['bag' => 2, 'shoe' => 3], $this->getContent($this->getCart()));
    }

    public function testWhatIsGoneIsNamed(): void
    {
        $this->product('bag');
        $this->product('shoe');
        $this->product('sock');
        $source = $this->cart(['bag' => 1, 'shoe' => 1, 'sock' => 1]);
        $this->product('shoe', ['status' => 2]);
        // There were enough of them back then
        $resource = $this->_objectManager->get(ResourceConnection::class);
        $resource->getConnection()->update(
            $resource->getTableName('quote_item'),
            ['qty' => 500],
            ['quote_id = ?' => $source, 'sku = ?' => 'sock']
        );
        $this->open($source);

        $this->assertSame(['bag' => 1, 'sock' => 1], $this->getContent($this->getCart()));
        $this->assertSame([
            'The products are in your cart.',
            '"The shoe" isn\'t available any more.',
            '"The sock" can\'t be ordered 500 times right now, so 1 is in your cart.',
        ], $this->takeMessages());
    }

    public function testACartThatWasOrdered(): void
    {
        $this->product('bag');
        $source = $this->cart(['bag' => 1]);
        $this->update($source, ['is_active' => 0]);
        $this->open($source);
        $this->assertSame([], $this->getContent($this->getCart()));
        $this->assertSame(['This cart was already ordered.'], $this->takeMessages());

        $this->open(999999);
        $this->assertSame(['This cart doesn\'t exist any more.'], $this->takeMessages());
    }

    /**
     * @magentoDataFixture Magento/Catalog/_files/product_simple_without_custom_options.php
     * @magentoDataFixture Magento/Store/_files/second_store.php
     */
    public function testItOpensInTheStoreViewOfTheCart(): void
    {
        $store = $this->_objectManager->get(StoreRepositoryInterface::class)->get('fixture_second_store');
        $source = $this->cart(['simple-2' => 2]);
        $this->update($source, ['store_id' => $store->getId()]);
        $this->open($source);

        $this->assertSame(['simple-2' => 2], $this->getContent($this->getCart()));
        $this->assertEquals($store->getId(), $this->getCart()->getStoreId());
        $this->assertSame(
            'fixture_second_store',
            $this->_objectManager->get(CookieManagerInterface::class)->getCookie('store')
        );
    }

    public function testNobodyCanTryOtherCartsOrUseOldLinks(): void
    {
        $this->product('bag');
        $source = $this->cart(['bag' => 1]);
        $query = $this->getQuery($source);
        $yesterday = intdiv(time(), 86400) - 1;
        $signature = $this->_objectManager->get(EncryptorInterface::class)
            ->hash("workflows_cart_link|$source|$yesterday|");
        $signature = rtrim(strtr(base64_encode(hex2bin($signature)), '+/', '-_'), '=');
        foreach ([
            ['k' => "$source-$yesterday-$signature"],
            ['k' => str_replace($source . '-', $source + 1 . '-', $query['k'])] + $query,
            ['k' => substr($query['k'], 0, -1) . 'x'],
            ['code' => 'GUESS'] + $query,
            ['k' => [$query['k']]],
            [],
        ] as $wrong) {
            $this->visit($wrong);
            $this->assertStringContainsString('This link doesn\'t work any more', $this->takeMessages()[0]);
        }
        $this->assertSame([], $this->getContent($this->getCart()));
    }

    public function testAProgramThatChecksTheLinkGetsNoCart(): void
    {
        $this->product('bag');
        $query = $this->getQuery($this->cart(['bag' => 1]));
        $this->getRequest()->setMethod('HEAD');
        $this->visit($query);

        $this->assertNull($this->getCart()->getId());
        $this->assertSame([], $this->takeMessages());
    }

    /**
     * @magentoDataFixture Magento/ConfigurableProduct/_files/product_configurable.php
     * @magentoDataFixture Magento/Catalog/_files/product_simple_with_custom_option_text_area.php
     */
    public function testChoicesComeAlongButNotWhatOthersKeepWithThem(): void
    {
        $products = $this->_objectManager->get(ProductRepositoryInterface::class);
        $configurable = $products->get('configurable', false, 1, true);
        $attribute = $configurable->getTypeInstance()->getConfigurableAttributes($configurable)->getFirstItem();
        $variant = $products->get('simple_20', false, 1, true);
        $color = [$attribute->getAttributeId() => $variant->getData('test_configurable')];
        $engraved = $products->get('simple_with_custom_option_text_area', false, 1, true);
        $optionId = (int) array_values($engraved->getOptions())[0]->getOptionId();

        $source = $this->_objectManager->create(Quote::class)->setStoreId(1)->setIsActive(true);
        $source->addProduct($configurable, new DataObject(['qty' => 1, 'super_attribute' => $color]));
        $source->addProduct($engraved, new DataObject([
            'qty' => 2,
            'options' => [$optionId => 'For Anna', 99 => ['secret_key' => 'x', 'quote_path' => 'a/passport.jpg']],
            'giftcard_recipient_email' => 'anna@example.com',
            'custom_price' => 0.01,
        ]));
        $this->_objectManager->get(CartRepositoryInterface::class)->save($source->collectTotals());
        $this->open((int) $source->getId());

        $items = array_values($this->getCart()->getAllVisibleItems());
        $this->assertSame([], array_slice($this->takeMessages(), 1));
        $this->assertCount(2, $items);
        $this->assertSame('simple_20', $items[0]->getSku());
        $this->assertSame([$optionId => 'For Anna'], $items[1]->getBuyRequest()->getData('options'));
        $kept = $items[1]->getOptionByCode('info_buyRequest')->getValue();
        $this->assertStringNotContainsString('anna@', $kept);
        $this->assertStringNotContainsString('secret_key', $kept);
        $this->assertGreaterThan(1, $items[1]->getPrice());

        $this->open((int) $source->getId());
        $this->assertCount(2, $this->getCart()->getAllVisibleItems(), 'The same choices are the same product');
        $this->assertSame([], $this->takeMessages());
    }

    public function testTheCodeIsFilledIn(): void
    {
        $this->product('bag');
        $this->rule('TENOFF');
        $this->rule('OTHER');
        $source = $this->cart(['bag' => 1]);
        $this->open($source, 'TENOFF');
        $this->assertSame('TENOFF', $this->getCart()->getCouponCode());
        $this->assertSame(
            ['The products are in your cart.', 'Your code TENOFF is applied.'],
            $this->takeMessages()
        );

        $this->open($source, 'OTHER');
        $this->assertSame('TENOFF', $this->getCart()->getCouponCode());
        $this->assertStringContainsString('already has the code TENOFF', $this->takeMessages()[0]);
    }

    public function testACodeThatDoesntFitIsNoError(): void
    {
        $this->product('bag');
        $this->open($this->cart(['bag' => 1]), 'NOSUCH');
        $this->assertSame(['bag' => 1], $this->getContent($this->getCart()));
        $this->assertSame('The code NOSUCH can\'t be used for this cart.', $this->takeMessages()[1]);
    }

    public function testALinkForWhateverCartTheVisitorHas(): void
    {
        $this->rule('TENOFF');
        $this->open(0, 'TENOFF');
        $this->assertSame(
            ['Your code is TENOFF. Enter it here once you have found something.'],
            $this->takeMessages()
        );
    }

    private function open(int $cartId, string $code = ''): void
    {
        $this->visit($this->getQuery($cartId, $code));
    }

    /**
     * @return array<string, string>
     */
    private function getQuery(int $cartId, string $code = ''): array
    {
        $url = $this->_objectManager->get(CartLink::class)->getUrl(1, $cartId, $code);
        $this->assertStringContainsString('/open-cart/?k=', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return $query;
    }

    /**
     * @param array<string, mixed> $query
     */
    private function visit(array $query): void
    {
        $this->startNextPage();
        $this->getRequest()->setDispatched(false)->setParams([])->setQueryValue($query);
        foreach ($query as $name => $value) {
            $this->getRequest()->setParam($name, $value);
        }
        $this->dispatch('open-cart/');
    }

    /**
     * With what is stored
     */
    private function startNextPage(): void
    {
        $session = $this->_objectManager->get(CheckoutSession::class);
        $cartId = $session->getQuoteId();
        $session->clearQuote()->setQuoteId($cartId);
        $this->takeMessages();
    }

    private function signIn(): void
    {
        $customer = $this->_objectManager->get(CustomerRepositoryInterface::class)->get(self::OWNER, 1);
        $this->_objectManager->get(CustomerSession::class)->setCustomerDataAsLoggedIn($customer);
    }

    private function getCart(): Quote
    {
        return $this->_objectManager->get(CheckoutSession::class)->getQuote();
    }

    /**
     * @return array<string, int> SKU => quantity
     */
    private function getContent(Quote $cart): array
    {
        $content = [];
        foreach ($cart->getAllVisibleItems() as $item) {
            $content[$item->getSku()] = (int) $item->getQty();
        }
        return $content;
    }

    /**
     * @return string[]
     */
    private function takeMessages(): array
    {
        $messages = $this->getMessages();
        $this->_objectManager->get(ManagerInterface::class)->getMessages(true);
        $this->_objectManager->get(CookieManagerInterface::class)->deleteCookie(MessagePlugin::MESSAGES_COOKIES_NAME);

        // They are escaped on their way to the browser
        return array_map(static fn (string $text): string => htmlspecialchars_decode($text, ENT_QUOTES), $messages);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function product(string $sku, array $data = []): void
    {
        $products = $this->_objectManager->get(ProductRepositoryInterface::class);
        if ($data !== []) {
            $products->save($products->get($sku, true, 0, true)->addData($data));
            return;
        }
        $products->save($this->_objectManager->create(Product::class)->addData([
            'type_id' => 'simple', 'attribute_set_id' => 4, 'website_ids' => [1], 'sku' => $sku,
            'name' => 'The ' . $sku, 'url_key' => $sku, 'price' => 20, 'status' => 1, 'visibility' => 4, 'weight' => 1,
            'stock_data' => ['use_config_manage_stock' => 1, 'qty' => 100, 'is_in_stock' => 1],
        ]));
    }

    /**
     * @param array<string, int> $content SKU => quantity
     */
    private function cart(array $content, string $owner = ''): int
    {
        $cart = $this->_objectManager->create(Quote::class)->setStoreId(1)->setIsActive(true);
        if ($owner !== '') {
            $cart->assignCustomer($this->_objectManager->get(CustomerRepositoryInterface::class)->get($owner, 1));
        } else {
            $cart->setCustomerIsGuest(true);
        }
        $cart->setCustomerNote('Ring twice');
        foreach ($content as $sku => $qty) {
            $cart->addProduct(
                $this->_objectManager->get(ProductRepositoryInterface::class)->get($sku, false, 1, true),
                new DataObject(['qty' => $qty])
            );
        }
        $cart->getShippingAddress()->addData(['lastname' => 'Owner', 'street' => 'Secret Street 7', 'city' => 'Berlin']);
        $this->_objectManager->get(CartRepositoryInterface::class)->save($cart->collectTotals());

        return (int) $cart->getId();
    }

    private function rule(string $code): void
    {
        $this->_objectManager->create(Rule::class)->setData([
            'name' => $code, 'is_active' => 1, 'website_ids' => [1], 'customer_group_ids' => [0, 1], 'coupon_type' => 2,
            'coupon_code' => $code, 'simple_action' => 'by_percent', 'discount_amount' => 10,
        ])->save();
    }

    /**
     * @return array<string, mixed>
     */
    private function getRow(int $cartId): array
    {
        $resource = $this->_objectManager->get(ResourceConnection::class);

        return $resource->getConnection()->fetchRow(
            $resource->getConnection()->select()->from($resource->getTableName('quote'))->where('entity_id = ?', $cartId)
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    private function update(int $cartId, array $data): void
    {
        $resource = $this->_objectManager->get(ResourceConnection::class);
        $resource->getConnection()->update($resource->getTableName('quote'), $data, ['entity_id = ?' => $cartId]);
    }
}

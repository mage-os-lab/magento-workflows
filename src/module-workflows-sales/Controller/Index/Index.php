<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Controller\Index;

use Magento\Checkout\Model\Session as CheckoutSession;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Request\Http as Request;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\App\Response\Http as Response;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Message\ManagerInterface as MessageManager;
use Magento\Framework\Stdlib\Cookie\CookieMetadataFactory;
use Magento\Framework\Stdlib\CookieManagerInterface;
use Magento\Quote\Api\CartRepositoryInterface;
use Magento\Quote\Model\Quote;
use Magento\Store\Api\StoreCookieManagerInterface;
use Magento\Store\Controller\Store\SwitchAction\CookieManager as SectionCookie;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\WorkflowsSales\Model\Cart\CartFiller;
use MageOS\WorkflowsSales\Model\Cart\CartLink;

/**
 * /open-cart/?k=…&code=…: what the link to a cart in an email leads to.
 *
 * Whoever opens it gets the products into their own cart. Nobody is signed in, and nothing says whose cart it
 * was. On the device where the cart was filled, or for its owner once signed in, it is simply the same cart.
 */
class Index implements HttpGetActionInterface
{
    /** In the session: the cart whose products were added */
    public const SESSION_SOURCE = 'workflows_cart_link_source';

    public function __construct(
        private readonly Request $request,
        private readonly Response $response,
        private readonly RedirectFactory $redirectFactory,
        private readonly MessageManager $messageManager,
        private readonly CartLink $cartLink,
        private readonly CartFiller $cartFiller,
        private readonly CheckoutSession $checkoutSession,
        private readonly CartRepositoryInterface $cartRepository,
        private readonly ResourceConnection $resourceConnection,
        private readonly StoreManagerInterface $storeManager,
        private readonly StoreCookieManagerInterface $storeCookieManager,
        private readonly SectionCookie $sectionCookie,
        private readonly CookieManagerInterface $cookieManager,
        private readonly CookieMetadataFactory $cookieMetadataFactory
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute(): Redirect
    {
        // Every visitor has another cart
        $this->response->setNoCacheHeaders();
        $redirect = $this->redirectFactory->create();
        if ($this->request->isHead()) {
            // A program that checks the link, nobody has opened it
            return $redirect->setPath('checkout/cart');
        }

        $code = $this->getParam('code');
        $sourceId = $this->cartLink->read($this->getParam('k'), $code);
        $source = $sourceId > 0 ? $this->getSource($sourceId) : null;
        if ($source !== null) {
            $this->useStore((int) $source['store_id']);
        }
        if ($sourceId === null) {
            $this->messageManager->addNoticeMessage((string) __(
                'This link doesn\'t work any more. If you have an account, sign in to see your cart.'
            ));
        } elseif ($sourceId > 0 && $source === null) {
            $this->messageManager->addNoticeMessage((string) __('This cart doesn\'t exist any more.'));
        } elseif ($source !== null && !$source['is_active']) {
            $this->messageManager->addNoticeMessage((string) __('This cart was already ordered.'));
        } else {
            $this->open($this->checkoutSession->getQuote(), $sourceId, $code);
        }

        return $redirect->setPath('checkout/cart');
    }

    /**
     * @throws LocalizedException
     */
    private function open(Quote $cart, int $sourceId, string $code): void
    {
        if ($sourceId > 0 && (int) $cart->getId() !== $sourceId) {
            $result = $this->cartFiller->fill($cart, $sourceId);
            if ($result['added'] > 0) {
                $this->save($cart);
                $this->checkoutSession->setData(self::SESSION_SOURCE, $sourceId);
                $this->messageManager->addSuccessMessage((string) __('The products are in your cart.'));
            }
            array_map($this->messageManager->addNoticeMessage(...), $result['problems']);
        }
        if ($code !== '') {
            $this->useCode($cart, $code);
        }
    }

    /**
     * @throws LocalizedException
     */
    private function useCode(Quote $cart, string $code): void
    {
        $current = (string) $cart->getCouponCode();
        if (!$cart->getId() || !$cart->getAllVisibleItems()) {
            $this->messageManager->addNoticeMessage(
                (string) __('Your code is %1. Enter it here once you have found something.', $code)
            );
        } elseif ($current !== '' && strcasecmp($current, $code) !== 0) {
            $this->messageManager->addNoticeMessage((string) __(
                'Your cart already has the code %1, and only one can be used. To use %2 instead, enter it here.',
                $current,
                $code
            ));
        } elseif ($current === '') {
            $this->save($cart->setCouponCode($code));
            strcasecmp((string) $cart->getCouponCode(), $code) === 0
                ? $this->messageManager->addSuccessMessage((string) __('Your code %1 is applied.', $code))
                : $this->messageManager->addNoticeMessage(
                    (string) __('The code %1 can\'t be used for this cart.', $code)
                );
        }
    }

    /**
     * As Magento does when a product is added
     *
     * @throws LocalizedException
     */
    private function save(Quote $cart): void
    {
        $cart->getBillingAddress();
        $cart->getShippingAddress()->setCollectShippingRates(true);
        $cart->setTotalsCollectedFlag(false)->collectTotals();
        $this->cartRepository->save($cart);
        $this->checkoutSession->setQuoteId($cart->getId());

        // The browser keeps the small cart at the top until one of these changes: the first is for Luma, the
        // second for Hyvä. Magento only changes them after a form was sent.
        $this->sectionCookie->setCookieForStore($this->storeManager->getStore());
        $this->cookieManager->setPublicCookie(
            'private_content_version',
            bin2hex(random_bytes(16)),
            $this->cookieMetadataFactory->createPublicCookieMetadata()->setDurationOneYear()->setPath('/')
                ->setSecure($this->request->isSecure())->setHttpOnly(false)->setSameSite('Lax')
        );
    }

    /**
     * Only what the link needs, nothing about the person
     *
     * @return array<string, string>|null
     */
    private function getSource(int $quoteId): ?array
    {
        $connection = $this->resourceConnection->getConnection('checkout');

        return $connection->fetchRow(
            $connection->select()
                ->from($this->resourceConnection->getTableName('quote', 'checkout'), ['store_id', 'is_active'])
                ->where('entity_id = ?', $quoteId)
        ) ?: null;
    }

    /**
     * The store view of the cart, if the address of the link doesn't say which one it is
     */
    private function useStore(int $storeId): void
    {
        $store = $this->storeManager->getStores()[$storeId] ?? null;
        if ($store !== null && $store->getIsActive() && (int) $this->storeManager->getStore()->getId() !== $storeId) {
            $this->storeManager->setCurrentStore($storeId);
            $this->storeCookieManager->setStoreCookie($store);
        }
    }

    private function getParam(string $name): string
    {
        $value = $this->request->getParam($name);

        return is_string($value) ? $value : '';
    }
}

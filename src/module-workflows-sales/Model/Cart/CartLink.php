<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Model\Cart;

use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;

/**
 * The link in an email that brings the products of a cart to whatever device it is opened on.
 *
 * It only says which cart, until when and, if wanted, with which coupon code. The signature covers all of
 * it, so nobody can try other carts or codes. What the link does is up to Controller\Index\Index.
 */
class CartLink
{
    public const PATH = 'open-cart/';
    private const VALID_DAYS = 30;
    private const DAY = 86400;

    public function __construct(
        private readonly EncryptorInterface $encryptor,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    /**
     * @param int $storeId
     * @param int $quoteId 0 for whatever cart the visitor has
     * @param string $couponCode
     * @return string
     */
    public function getUrl(int $storeId, int $quoteId, string $couponCode = ''): string
    {
        // Whole days, so that the link of a cart looks the same all day
        $lastDay = intdiv(time(), self::DAY) + self::VALID_DAYS;
        $query = ['k' => $quoteId . '-' . $lastDay . '-' . $this->sign($quoteId, $lastDay, $couponCode)];
        if ($couponCode !== '') {
            $query['code'] = $couponCode;
        }

        /** @var Store|null $store */
        $store = $this->storeManager->getStores()[$storeId] ?? $this->storeManager->getDefaultStoreView();

        return $store?->getBaseUrl(UrlInterface::URL_TYPE_LINK) . self::PATH . '?' . http_build_query($query);
    }

    /**
     * @param string $key parameter "k" of the link
     * @param string $couponCode parameter "code"
     * @return int|null ID of the cart, null when the link is wrong or too old
     */
    public function read(string $key, string $couponCode = ''): ?int
    {
        if (!preg_match('/^(\d{1,10})-(\d{1,6})-([\w-]{43})$/D', $key, $parts)) {
            return null;
        }
        $isValid = hash_equals($this->sign((int) $parts[1], (int) $parts[2], $couponCode), $parts[3]);

        return $isValid && (int) $parts[2] >= intdiv(time(), self::DAY) ? (int) $parts[1] : null;
    }

    private function sign(int $quoteId, int $lastDay, string $couponCode): string
    {
        // HMAC with the encryption key of the shop
        $signature = (string) hex2bin($this->encryptor->hash("workflows_cart_link|$quoteId|$lastDay|$couponCode"));

        // phpcs:ignore Magento2.Functions.DiscouragedFunction
        return rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
    }
}

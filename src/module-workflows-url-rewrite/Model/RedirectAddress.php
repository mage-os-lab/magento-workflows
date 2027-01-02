<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsUrlRewrite\Model;

use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use Magento\UrlRewrite\Helper\UrlRewrite as UrlRewriteHelper;

/**
 * Turns the addresses a merchant types into the form Magento keeps them in.
 */
class RedirectAddress
{
    private const MAX_LENGTH = 255;

    public function __construct(
        private readonly StoreManagerInterface $storeManager,
        private readonly UrlRewriteHelper $urlRewriteHelper
    ) {
    }

    /**
     * The old address: always a path of this shop
     *
     * @throws LocalizedException
     */
    public function from(string $address): string
    {
        if (strpbrk($address, '?#') !== false) {
            throw new LocalizedException(
                __('A redirect can\'t look at the part after "?" or "#". Leave it out: %1', $address)
            );
        }
        $path = $this->destination($address, 0)[1] ?? null;
        if ($path === null) {
            throw new LocalizedException(__('"%1" is not an address of this shop.', $address));
        }
        if ($path === '') {
            throw new LocalizedException(__('The home page can\'t be redirected.'));
        }
        $this->urlRewriteHelper->validateRequestPath($path);
        return $this->checked($path);
    }

    /**
     * The new address: a path of this shop or a full web address
     *
     * @throws LocalizedException
     */
    public function to(string $address): string
    {
        if (!$this->isUrl($address) && preg_match('#^([a-z][a-z0-9+.-]*:|//|\\\\)#i', $address)) {
            throw new LocalizedException(
                __('"%1" is not a web address. Use a path of this shop or an address with https://.', $address)
            );
        }
        if ($this->isUrl($address)) {
            $scheme = (string)strstr($address, ':', true);
            return $this->checked(strtolower($scheme) . substr($address, strlen($scheme)));
        }
        $path = ltrim($address, '/');
        if ($path === '') {
            // Magento can't keep an empty target
            throw new LocalizedException(__('For the home page, enter its full address with https://.'));
        }
        return $this->checked($path);
    }

    /**
     * The path of an address in this shop, without the part after "?" or "#". Null for other websites.
     *
     * @return array{int, string}|null store and path
     */
    public function destination(string $address, int $storeId): ?array
    {
        $address = substr($address, 0, strcspn($address, '?#'));
        if (!$this->isUrl($address)) {
            return [$storeId, ltrim($address, '/')];
        }
        $address = $this->withoutScheme($address);
        $match = null;
        /** @var Store $store */
        foreach ($this->storeManager->getStores() as $store) {
            $base = $this->withoutScheme((string)$store->getBaseUrl());
            if (stripos($address . '/', $base) === 0) {
                $candidate = ltrim(substr($address, strlen($base)), '/');
                // the longest base URL wins, for shops with /de/ and /en/
                $id = (int)$store->getId();
                if ($match === null || strlen($candidate) < strlen($match[1])
                    || (strlen($candidate) === strlen($match[1]) && $id === $storeId)
                ) {
                    $match = [$id, $candidate];
                }
            }
        }
        return $match;
    }

    private function isUrl(string $address): bool
    {
        return (bool)preg_match('#^https?://[^/\s]#i', $address);
    }

    private function withoutScheme(string $url): string
    {
        return (string)preg_replace('#^https?://#i', '', $url);
    }

    /**
     * @throws LocalizedException
     */
    private function checked(string $address): string
    {
        if (preg_match('/[\s\x00-\x1f\x7f]/', $address)) {
            throw new LocalizedException(__('"%1" contains a space or line break.', $address));
        }
        if (mb_strlen($address) > self::MAX_LENGTH) {
            throw new LocalizedException(__('The address is longer than %1 characters.', self::MAX_LENGTH));
        }
        return $address;
    }
}

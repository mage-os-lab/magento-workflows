<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Stub;

use Magento\Backend\Model\UrlInterface;

/**
 * Admin URLs as Magento writes them: route/name/value
 */
class StubBackendUrl implements UrlInterface
{
    public function getUrl($routePath = null, $routeParams = null)
    {
        $url = 'https://shop.test/admin/' . $routePath;
        foreach ((array) $routeParams as $name => $value) {
            // _nosecret and others are for the URL builder itself
            $url .= is_scalar($value) && $name[0] !== '_' ? '/' . $name . '/' . $value : '';
        }
        return $url . (isset($routeParams['_query']) ? '?' . urldecode(http_build_query($routeParams['_query'])) : '');
    }

    public function getUseSession()
    {
        return false;
    }

    public function getBaseUrl($params = [])
    {
        return '';
    }

    public function getCurrentUrl()
    {
        return '';
    }

    public function getRouteUrl($routePath = null, $routeParams = null)
    {
        return '';
    }

    public function addSessionParam()
    {
        return $this;
    }

    public function addQueryParams(array $data)
    {
        return $this;
    }

    public function setQueryParam($key, $data)
    {
        return $this;
    }

    public function escape($value)
    {
        return $value;
    }

    public function getDirectUrl($url, $params = [])
    {
        return $url;
    }

    public function sessionUrlVar($html)
    {
        return $html;
    }

    public function isOwnOriginUrl()
    {
        return true;
    }

    public function getRedirectUrl($url)
    {
        return $url;
    }

    public function setScope($params)
    {
        return $this;
    }

    public function getSecretKey($routeName = null, $controller = null, $action = null)
    {
        return '';
    }

    public function useSecretKey()
    {
        return false;
    }

    public function turnOnSecretKey()
    {
        return $this;
    }

    public function turnOffSecretKey()
    {
        return $this;
    }

    public function renewSecretUrls()
    {
        return $this;
    }

    public function getStartupPageUrl()
    {
        return '';
    }

    public function findFirstAvailableMenu()
    {
        return '';
    }

    public function setSession($session)
    {
        return $this;
    }

    public function getAreaFrontName()
    {
        return 'admin';
    }
}

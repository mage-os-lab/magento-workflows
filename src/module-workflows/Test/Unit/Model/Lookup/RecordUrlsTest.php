<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Lookup;

use MageOS\Workflows\Model\Lookup\RecordUrls;
use MageOS\Workflows\Test\Unit\Stub\StubBackendUrl;
use PHPUnit\Framework\TestCase;

class RecordUrlsTest extends TestCase
{
    public function testLinksOnlyToPagesThatOpen(): void
    {
        $withoutKeys = new RecordUrls(new StubBackendUrl(), ['company' => 'b2b/company/edit/entity_id']);
        $this->assertSame('https://shop.test/admin/sales/order/view/order_id/9', $withoutKeys->getLink('sales_order', 9));
        $this->assertSame('https://shop.test/admin/customer/index/edit/id/7', $withoutKeys->getLink('customer', 7));
        $this->assertSame('https://shop.test/admin/b2b/company/edit/entity_id/3', $withoutKeys->getLink('company', 3));
        foreach ([['quote', 4], ['none', 1], ['', 1], ['sales_order', 0]] as [$type, $id]) {
            $this->assertSame('', $withoutKeys->getLink($type, $id));
        }

        $withKeys = new RecordUrls(new class extends StubBackendUrl {
            public function useSecretKey()
            {
                return true;
            }
        });
        $this->assertSame('https://shop.test/admin/sales/order/view/order_id/9', $withKeys->getLink('sales_order', 9));
        $this->assertSame('', $withKeys->getLink('customer', 7), 'Would lead to the dashboard');
        $this->assertSame('https://shop.test/admin/customer/index/edit/id/7', $withKeys->get('customer', 7));
    }
}

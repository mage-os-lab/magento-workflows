<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTags\Test\Unit\Model;

use Magento\Framework\AuthorizationInterface;
use MageOS\Tags\Model\RecordPermission;
use MageOS\Workflows\Test\Unit\Stub\StubBackendUrl;
use MageOS\WorkflowsSales\Model\Rule\Condition\Order\Attribute;
use MageOS\WorkflowsTags\Model\EditorConfig;
use PHPUnit\Framework\TestCase;

class EditorConfigTest extends TestCase
{
    public function testSuggestsTagsOfRecordsThePersonCanOpen(): void
    {
        $authorization = new class implements AuthorizationInterface {
            public function isAllowed($resource, $privilege = null)
            {
                return $resource === 'Magento_Sales::actions_view';
            }
        };

        $address = 'https://shop.test/admin/mageos_tags/record/suggest/type/order';
        $this->assertSame(
            ['endpoints' => [
                'suggest:order.add_tags/tags' => $address,
                'suggest:order.remove_tags/tags' => $address,
                'suggest:data.find_orders/tags' => $address,
                'suggest:' . Attribute::class . '/tags' => $address,
            ]],
            (new EditorConfig(new RecordPermission($authorization), new StubBackendUrl()))->getConfig()
        );
    }
}

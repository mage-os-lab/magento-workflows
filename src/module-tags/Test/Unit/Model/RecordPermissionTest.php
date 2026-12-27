<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Test\Unit\Model;

use Magento\Framework\AuthorizationInterface;
use MageOS\Tags\Model\RecordPermission;
use PHPUnit\Framework\TestCase;

class RecordPermissionTest extends TestCase
{
    public function testWhoeverCantOpenARecordCantTouchItsTags(): void
    {
        $permission = $this->allow('MageOS_Tags::order_tags', 'MageOS_Tags::order_fields', 'Magento_Customer::manage');

        $this->assertFalse($permission->canView('order'));
        $this->assertFalse($permission->canChange('order'));
        $this->assertFalse($permission->canChangeOrderFields());
        $this->assertTrue($permission->canView('customer'));
        $this->assertFalse($permission->canChange('customer'));
    }

    public function testEachKindOfRecordHasItsOwnPermission(): void
    {
        $permission = $this->allow(
            'Magento_Sales::actions_view',
            'Magento_Catalog::products',
            'MageOS_Tags::product_tags',
            'MageOS_Tags::order_fields'
        );

        $this->assertTrue($permission->canChange('product'));
        $this->assertFalse($permission->canChange('order'));
        $this->assertTrue($permission->canChangeOrderFields());
    }

    public function testUnknownKindsAreNeverAllowed(): void
    {
        $permission = $this->allow('MageOS_Tags::cart_tags', '');

        $this->assertFalse($permission->canView('cart'));
        $this->assertFalse($permission->canChange(''));
    }

    private function allow(string ...$resources): RecordPermission
    {
        return new RecordPermission(new class ($resources) implements AuthorizationInterface {
            /** @param string[] $allowed */
            public function __construct(private readonly array $allowed)
            {
            }

            public function isAllowed($resource, $privilege = null)
            {
                return in_array($resource, $this->allowed, true);
            }
        });
    }
}

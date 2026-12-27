<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);


namespace MageOS\TagsGraphQl\Test\Unit\Model;

use Magento\Authorization\Model\UserContextInterface;
use MageOS\TagsGraphQl\Test\PermissionFixture;
use PHPUnit\Framework\TestCase;

class AccessTest extends TestCase
{
    private const ORDER = 'Magento_Sales::actions_view';
    private const CUSTOMER = 'Magento_Customer::manage';
    private const PRODUCT = 'Magento_Catalog::products';
    private const TAGS = 'MageOS_Tags::tags';
    private const NOTE = 'MageOS_Tags::customer_note';
    private const FIELDS = 'MageOS_Tags::order_fields';

    public function testShopperAndMissingActorIdsAreDeniedBeforeAnyRoleMatches(): void
    {
        $resources = [self::TAGS, self::ORDER, self::CUSTOMER, self::NOTE, self::FIELDS, 'MageOS_Tags::order_tags'];
        foreach ([
            [UserContextInterface::USER_TYPE_CUSTOMER, 1],
            [UserContextInterface::USER_TYPE_GUEST, 1],
            [UserContextInterface::USER_TYPE_ADMIN, 0],
            [UserContextInterface::USER_TYPE_INTEGRATION, null],
            [99, 1],
        ] as [$kind, $id]) {
            $access = PermissionFixture::grant($kind, $id, $resources);
            $this->assertFalse($access->isAllowed('adminRecordTags', 'order'));
            $this->assertFalse($access->isAllowed('updateAdminRecordTags', 'order'));
            $this->assertFalse($access->isAllowed('adminOrderFields'));
            $this->assertFalse($access->isAllowed('setAdminOrderField'));
            $this->assertFalse($access->isAllowed('removeAdminOrderField'));
            $this->assertFalse($access->isAllowed('adminCustomerNote'));
            $this->assertFalse($access->isAllowed('saveAdminCustomerNote'));
        }
    }

    public function testEveryOperationRequiresBothResourcesForAdminsAndIntegrations(): void
    {
        $operations = [
            ['adminRecordTags', 'order', self::ORDER, self::TAGS],
            ['adminRecordTags', 'product', self::PRODUCT, self::TAGS],
            ['adminRecordTags', 'customer', self::CUSTOMER, self::TAGS],
            ['updateAdminRecordTags', 'order', self::ORDER, 'MageOS_Tags::order_tags'],
            ['updateAdminRecordTags', 'customer', self::CUSTOMER, 'MageOS_Tags::customer_tags'],
            ['updateAdminRecordTags', 'product', self::PRODUCT, 'MageOS_Tags::product_tags'],
            ['adminOrderFields', '', self::ORDER, self::TAGS],
            ['setAdminOrderField', '', self::ORDER, self::FIELDS],
            ['removeAdminOrderField', '', self::ORDER, self::FIELDS],
            ['adminCustomerNote', '', self::CUSTOMER, self::NOTE],
            ['saveAdminCustomerNote', '', self::CUSTOMER, self::NOTE],
        ];
        foreach ([UserContextInterface::USER_TYPE_ADMIN, UserContextInterface::USER_TYPE_INTEGRATION] as $kind) {
            foreach ($operations as [$field, $type, $record, $action]) {
                $both = PermissionFixture::grant($kind, 1, [$record, $action]);
                $this->assertTrue($both->isAllowed($field, $type), $field);
                $this->assertFalse(PermissionFixture::grant($kind, 1, [$record])->isAllowed($field, $type));
                $this->assertFalse(PermissionFixture::grant($kind, 1, [$action])->isAllowed($field, $type));
            }
        }
    }

    public function testAnUnrelatedGrantDoesNotAuthorizeChangesOrNewOperations(): void
    {
        $access = PermissionFixture::grant(UserContextInterface::USER_TYPE_ADMIN, 1, [
            self::TAGS,
            self::ORDER,
            self::CUSTOMER,
            'MageOS_Tags::customer_tags',
        ]);
        $this->assertFalse($access->isAllowed('adminCustomerNote'));
        $this->assertFalse($access->isAllowed('adminRecordTags', 'cart'));
        $this->assertFalse($access->isAllowed('updateAdminRecordTags', 'order'));
        $this->assertFalse($access->isAllowed('newAdminOperation', 'customer'));
    }
}

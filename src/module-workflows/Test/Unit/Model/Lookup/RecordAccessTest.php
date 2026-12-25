<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Lookup;

use Magento\Framework\Authorization\RoleLocatorInterface;
use Magento\Framework\Exception\AuthorizationException;
use MageOS\Workflows\Api\EntityLookupInterface;
use MageOS\Workflows\Model\Lookup\EntityLookupPool;
use MageOS\Workflows\Model\Lookup\RecordAccess;
use MageOS\Workflows\Test\Unit\Stub\StubAuthorization;
use PHPUnit\Framework\TestCase;

/**
 * Somebody who may test workflows, but not open customers in the admin, must
 * not get a list of all customers instead.
 */
class RecordAccessTest extends TestCase
{
    public function testAUserOnlySeesRecordsTheyCanOpenInTheAdmin(): void
    {
        $access = $this->access('3');

        $this->assertTrue($access->isAllowed('sales_order'));
        $this->assertFalse($access->isAllowed('customer'));
        $this->assertTrue($access->isAllowed('something_of_another_module'));
        $this->expectException(AuthorizationException::class);
        $access->assertAllowed('customer');
    }

    public function testCommandsAndRunsInTheBackgroundSeeEverything(): void
    {
        $this->assertTrue($this->access(null)->isAllowed('customer'));
        $this->assertTrue($this->access('')->isAllowed('customer'));
    }

    public function testTheSearchHasNothingOfOtherRecords(): void
    {
        $lookup = new class implements EntityLookupInterface {
            public function search(string $query, int $limit): array
            {
                return [['id' => 5, 'label' => 'jane@example.com']];
            }

            public function findIds(string $query, int $limit): array
            {
                return [5];
            }

            public function getLabels(array $ids): array
            {
                return [5 => 'jane@example.com'];
            }
        };
        $pool = new EntityLookupPool($this->access('3'), ['sales_order' => $lookup, 'customer' => $lookup]);

        $this->assertSame([], $pool->search('customer', ''));
        $this->assertSame([], $pool->getLabels('customer', [5]));
        $this->assertSame(['sales_order' => [5]], $pool->findIds('jane'));
        $this->assertFalse($pool->has('customer'));
        $this->assertCount(1, $pool->search('sales_order', ''));
    }

    private function access(?string $roleId): RecordAccess
    {
        return new RecordAccess(
            new StubAuthorization(['Magento_Customer::manage']),
            new class ($roleId) implements RoleLocatorInterface {
                public function __construct(private readonly ?string $roleId)
                {
                }

                /**
                 * @inheritDoc
                 */
                public function getAclRoleId()
                {
                    return $this->roleId;
                }
            },
            ['sales_order' => 'Magento_Sales::actions_view', 'customer' => 'Magento_Customer::manage']
        );
    }
}

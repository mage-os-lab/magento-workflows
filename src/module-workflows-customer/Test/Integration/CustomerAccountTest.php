<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Test\Integration;

use Magento\Customer\Api\AccountManagementInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Customer\Api\Data\GroupInterface;
use Magento\Customer\Api\GroupRepositoryInterface;
use Magento\Customer\Model\Address;
use Magento\Customer\Model\Customer;
use Magento\Customer\Model\ResourceModel\Customer as CustomerResource;
use MageOS\CommonAsyncEvents\Model\ProcessedCustomerAddressesRegistry;
use MageOS\Workflows\Model\Queue\EntityCacheCleaner;
use MageOS\WorkflowsTriggersCore\Test\Integration\RunsWorkflows;
use PHPUnit\Framework\TestCase;

/**
 * A customer account from the registration to the end
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class CustomerAccountTest extends TestCase
{
    use RunsWorkflows;

    private const CONDITION = 'MageOS\WorkflowsCustomer\Model\Rule\Condition\Customer';

    protected function setUp(): void
    {
        $this->holdQueue();
    }

    public function testARegistrationMovesTheCustomerToAGroup(): void
    {
        $created = $this->workflow('customer.created', 'customer', [
            ['customer.assign_group', ['group_id' => '2']],
        ], $this->condition(self::CONDITION, 'email', '{}', '@example.com'));
        $moved = $this->workflow('customer.group_changed', 'customer', [
            ['flow.log', ['message' => '{{ trigger.from_group_id }} to {{ trigger.to_group_id }}']],
        ]);
        $jane = $this->register('jane@example.com');
        $other = $this->register('joe@example.org');
        $this->work();

        self::assertSame(['complete', 'skipped'], array_column($this->runs($created), 'status'));
        self::assertSame([2, 1], [$this->getGroup($jane), $this->getGroup($other)]);
        self::assertSame([$jane, 'complete'], [$this->onlyRun($moved)['entity'], $this->onlyRun($moved)['status']]);
        self::assertSame('General to Wholesale', $this->onlyRun($moved)['output']['message']);
    }

    public function testARegistrationIsStillNewWhenTheSaveFinishesInAnotherSecond(): void
    {
        $created = $this->workflow('customer.created', 'customer', [['flow.log', ['message' => 'Welcome']]]);
        $updated = $this->workflow('customer.updated', 'customer', [['flow.log', ['message' => 'Changed']]]);
        $date = '2025-01-01 10:00:00';
        $jane = $this->register('jane@example.com', $date);
        $this->work();

        self::assertSame($jane, $this->onlyRun($created)['entity']);
        self::assertSame([], $this->runs($updated));
        $customer = $this->om()->get(CustomerRepositoryInterface::class)->getById($jane);
        self::assertSame($date, $customer->getCreatedAt());
        self::assertNotSame($date, $customer->getUpdatedAt());
    }

    public function testEditingAnAccountInItsFirstSecondDoesNotWelcomeItAgain(): void
    {
        $created = $this->workflow('customer.created', 'customer', [['flow.log', ['message' => 'Welcome']]]);
        $updated = $this->workflow('customer.updated', 'customer', [['flow.log', ['message' => 'Changed']]]);
        $jane = $this->register('jane@example.com');
        $this->work();
        $this->om()->get(EntityCacheCleaner::class)->clean();

        $resource = $this->om()->get(CustomerResource::class);
        $customer = $this->om()->create(Customer::class);
        $resource->load($customer, $jane);
        // Saving store metadata alone must trigger neither event.
        $customer->setCreatedIn('Test store');
        $resource->save($customer);
        // The commit observer receives equal timestamps, independently of the speed of this test.
        $customer->setUpdatedAt($customer->getCreatedAt());
        $this->work();
        self::assertSame($jane, $this->onlyRun($created)['entity']);
        self::assertSame([], $this->runs($updated));

        $customer->setLastname('Smith');
        $resource->save($customer);
        $customer->setUpdatedAt($customer->getCreatedAt());
        $this->work();
        self::assertSame($jane, $this->onlyRun($created)['entity']);
        self::assertSame($jane, $this->onlyRun($updated)['entity']);
    }

    /**
     * The consumer stays the same process for days
     */
    public function testEveryChangeOfTheSameCustomerCounts(): void
    {
        $id = $this->workflow('customer.updated', 'customer', [
            ['flow.log', ['message' => '{{ trigger.lastname }}']],
        ]);
        $change = $this->workflow('customer.address_changed', 'customer', [
            ['customer.set_attribute', ['attribute_code' => 'lastname', 'value' => '{{ trigger.city }}']],
        ]);
        $jane = $this->register('jane@example.com');
        $this->work();
        foreach (['Berlin', 'Hamburg'] as $city) {
            $this->saveAddress($jane, $city);
            $this->work();
        }

        self::assertSame(['complete', 'complete'], array_column($this->runs($change), 'status'));
        self::assertSame(['Berlin', 'Hamburg'], array_column(array_column($this->runs($id), 'output'), 'message'));
        $addresses = $this->om()->get(CustomerRepositoryInterface::class)->getById($jane)->getAddresses();
        self::assertEqualsCanonicalizing(
            ['Berlin', 'Hamburg'],
            array_map(static fn ($address) => $address->getCity(), $addresses)
        );
    }

    public function testEachAddressHasItsOwnRegistryEntry(): void
    {
        $registry = $this->om()->create(ProcessedCustomerAddressesRegistry::class);
        $first = $this->om()->create(Address::class)->setId(11);
        $second = $this->om()->create(Address::class)->setId(12);
        $registry->setCustomerAddressProcessed($first);
        self::assertTrue($registry->isCustomerProcessed($first));
        self::assertFalse($registry->isCustomerProcessed($second));
        self::assertFalse($first->hasData('address_id'));
        self::assertFalse($second->hasData('address_id'));
        $second->setData('address_id', 11);
        self::assertTrue($registry->isCustomerProcessed($second));
    }

    public function testAGroupThatIsGoneFailsAndADeletedCustomerLeavesNoData(): void
    {
        $groups = $this->om()->get(GroupRepositoryInterface::class);
        $group = $groups->save(
            $this->om()->create(GroupInterface::class)->setCode('Test buyers')->setTaxClassId(3)
        );
        $created = $this->workflow('customer.created', 'customer', [
            ['customer.assign_group', ['group_id' => (string) $group->getId()]],
            ['customer.delete', ['confirm' => true]],
        ]);
        $deleted = $this->workflow('customer.deleted', 'none', [
            ['flow.log', ['message' => '{{ trigger.customer_id }}']],
        ]);
        $delete = $this->workflow('customer.updated', 'customer', [['customer.delete', ['confirm' => true]]]);
        $groups->deleteById((int) $group->getId());
        $jane = $this->register('jane@example.com');
        $this->work();
        self::assertSame(['failed', ['failed']], $this->outcome($created));
        self::assertStringContainsString('doesn\'t exist anymore', $this->onlyRun($created)['error']);

        $customers = $this->om()->get(CustomerRepositoryInterface::class);
        $customers->save($customers->getById($jane)->setFirstname('Janet'));
        $this->work();
        self::assertSame(['complete', ['complete']], $this->outcome($delete), $this->onlyRun($delete)['error']);
        self::assertSame((string) $jane, $this->onlyRun($deleted)['output']['message']);
        self::assertStringNotContainsString('jane', strtolower((string) json_encode($this->onlyRun($deleted))));
        $this->expectException(\Magento\Framework\Exception\NoSuchEntityException::class);
        $customers->getById($jane);
    }

    private function register(string $email, ?string $createdAt = null): int
    {
        $customer = $this->om()->create(CustomerInterface::class)
            ->setEmail($email)
            ->setFirstname(ucfirst((string) strstr($email, '@', true)))
            ->setLastname('Doe')
            ->setStoreId(1)
            ->setWebsiteId(1);
        if ($createdAt !== null) {
            $customer->setCreatedAt($createdAt);
        }
        $customerId = (int) $this->om()->get(AccountManagementInterface::class)
            ->createAccount($customer, 'Password1!')->getId();
        $this->commit();
        return $customerId;
    }

    private function saveAddress(int $customerId, string $city): void
    {
        $address = $this->om()->create(\Magento\Customer\Api\Data\AddressInterface::class)
            ->setCustomerId($customerId)
            ->setFirstname('Jane')
            ->setLastname('Doe')
            ->setStreet(['Main Street 1'])
            ->setCity($city)
            ->setPostcode('10115')
            ->setCountryId('DE')
            ->setRegionId(82)
            ->setTelephone('123');
        $this->om()->get(\Magento\Customer\Api\AddressRepositoryInterface::class)->save($address);
    }

    private function getGroup(int $customerId): int
    {
        return (int) $this->db()->fetchOne(
            'SELECT group_id FROM ' . $this->table('customer_entity') . ' WHERE entity_id = ?',
            [$customerId]
        );
    }
}

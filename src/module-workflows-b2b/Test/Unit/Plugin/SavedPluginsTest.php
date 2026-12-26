<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsB2b\Test\Unit\Plugin;

use Magento\Framework\Model\AbstractModel;
use MageOS\B2BCompany\Model\ResourceModel\Company as CompanyResource;
use MageOS\B2BCompany\Model\ResourceModel\CompanyAddress as AddressResource;
use MageOS\B2BCompany\Model\ResourceModel\CompanyMember as MemberResource;
use MageOS\WorkflowsB2b\Model\CompanyData;
use MageOS\WorkflowsB2b\Model\CompanyEvents;
use MageOS\WorkflowsB2b\Plugin\AddressSavedPlugin;
use MageOS\WorkflowsB2b\Plugin\CompanySavedPlugin;
use MageOS\WorkflowsB2b\Plugin\MemberSavedPlugin;
use MageOS\WorkflowsTriggersCore\Test\Unit\Stub\RecordingEventPublisher;
use PHPUnit\Framework\TestCase;

class SavedPluginsTest extends TestCase
{
    private RecordingEventPublisher $publisher;
    private CompanyEvents $events;

    public function setUp(): void
    {
        $this->publisher = new RecordingEventPublisher();
        $data = new class () extends CompanyData {
            public function __construct()
            {
            }

            public function getCompany(int $companyId): ?array
            {
                return ['entity_id' => $companyId, 'name' => 'Miller Ltd.', 'store_id' => 3];
            }

            public function getMember(int $memberId): ?array
            {
                return ['entity_id' => $memberId, 'company_id' => 7, 'role' => 'admin'];
            }

            public function getAddress(int $addressId): ?array
            {
                return ['entity_id' => $addressId, 'company_id' => 7];
            }
        };
        $this->events = new CompanyEvents($this->publisher, $data);
    }

    /**
     * Saves a record: with an ID it exists already and gets the new data
     */
    private function save(object $plugin, string $resource, array $old, array $new): void
    {
        $record = new class ($old, $new) extends AbstractModel {
            public function __construct(array $old, array $new)
            {
                $this->_data = $new + $old;
                $this->_origData = $old === [] ? null : $old;
            }

            public function getId()
            {
                return $this->_data['id'] ?? null;
            }
        };
        $plugin->aroundSave(
            (new \ReflectionClass($resource))->newInstanceWithoutConstructor(),
            static fn (AbstractModel $record): AbstractModel => $record->setData('id', 12),
            $record
        );
    }

    public function testCompanies(): void
    {
        $plugin = new CompanySavedPlugin($this->events);
        $this->save($plugin, CompanyResource::class, [], ['name' => 'Miller Ltd.', 'status' => 1]);
        $this->save($plugin, CompanyResource::class, ['id' => 12, 'status' => '1'], ['status' => 2]);
        $this->save($plugin, CompanyResource::class, ['id' => 12, 'status' => '2'], ['status' => 2, 'name' => 'New']);

        $this->assertSame([
            ['event' => 'company.created', 'data' => ['entity_id' => 12, 'store_id' => 3]],
            ['event' => 'company.status_changed', 'data' => [
                'entity_id' => 12, 'store_id' => 3, 'from_status' => 'pending', 'to_status' => 'approved',
            ]],
        ], $this->publisher->published);
    }

    public function testMembersAndAddresses(): void
    {
        $plugin = new MemberSavedPlugin($this->events);
        $this->save($plugin, MemberResource::class, [], ['role_code' => 'buyer']);
        $this->save($plugin, MemberResource::class, ['id' => 12, 'role_code' => 'buyer'], ['role_code' => 'admin']);
        $this->save($plugin, MemberResource::class, ['id' => 12, 'role_code' => 'buyer'], ['status' => 2]);
        $this->save(new AddressSavedPlugin($this->events), AddressResource::class, [], ['type' => 'shipping']);

        $this->assertSame(
            ['company.member_added', 'company.member_role_changed', 'company.address_added'],
            array_column($this->publisher->published, 'event')
        );
        $this->assertSame('buyer', $this->publisher->published[1]['data']['previous_role']);
    }
}

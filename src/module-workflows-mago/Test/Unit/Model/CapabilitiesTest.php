<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsMago\Test\Unit\Model;

use Magento\Framework\Authorization\RoleLocatorInterface;
use MageOS\Workflows\Api\AdditionalPermissionsInterface;
use MageOS\Workflows\Api\NeedsSetupInterface;
use MageOS\Workflows\Api\TriggerMetadataProviderInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Editor\SearchWords;
use MageOS\Workflows\Model\Lookup\RecordAccess;
use MageOS\Workflows\Model\Trigger\TriggerAvailability;
use MageOS\Workflows\Model\Webapi\TriggerMetadata;
use MageOS\Workflows\Test\Unit\Stub\StubAction;
use MageOS\Workflows\Test\Unit\Stub\StubAuthorization;
use MageOS\Workflows\Test\Unit\Stub\StubBackendUrl;
use MageOS\WorkflowsMago\Model\Capabilities;
use PHPUnit\Framework\TestCase;

class CapabilitiesTest extends TestCase
{
    public function testOnlyStartsThatCanFireForVisibleRecords(): void
    {
        $catalog = $this->catalog();
        $triggers = $catalog->search('Inventory', 'trigger');
        self::assertSame(['Product Is Running Low'], array_column($triggers['items'], 'capability'));
        self::assertSame(1, $triggers['trigger_count']);
        self::assertSame(0, $triggers['action_count']);
        self::assertSame($triggers, $catalog->search('REORDER', 'trigger'));
        self::assertSame($triggers, $catalog->search('Products', 'trigger'));
        self::assertSame([], $catalog->search('inventory', 'action')['items']);
        self::assertSame([], $catalog->search('customer', 'trigger')['items']);
        self::assertSame([], $catalog->search('schedule', null)['items']);
        self::assertSame(1, $this->catalog([], [], true)->search('schedule', 'trigger')['trigger_count']);
    }

    public function testAPluralFindsTheSameSteps(): void
    {
        $catalog = $this->catalog([
            'a' => new StubAction('a', 'Set Category'),
            'b' => new StubAction('b', 'Get Categories'),
            'c' => new StubAction('c', 'Change Status'),
            'd' => new StubAction('d', 'Address Added'),
        ]);
        foreach (['category' => 2, 'categories' => 2, 'statuses' => 1, 'status' => 1, 'addresses' => 1] as $word => $count) {
            self::assertSame($count, $catalog->search($word, 'action')['action_count'], $word);
        }
    }

    public function testPrimaryAndAdditionalPermissionsApplyBeforeLookingAtSetup(): void
    {
        $extra = new class ('warehouse.edit', 'Edit warehouse') extends StubAction implements
            AdditionalPermissionsInterface,
            NeedsSetupInterface
        {
            public function getAdditionalPermissions(): array
            {
                return ['warehouse.manage'];
            }

            public function getMissingSetup(): ?array
            {
                throw new \LogicException('The setup of an inaccessible step should not be read.');
            }
        };
        $catalog = $this->catalog([
            'private' => new StubAction('private', 'Private', 'warehouse.manage'),
            'warehouse.edit' => $extra,
            'customer.edit' => new StubAction('customer.edit', 'Edit customer', null, ['customer']),
            'notify' => new StubAction('notify', 'Notify buyer'),
        ], ['warehouse.manage']);
        $answer = $catalog->search('', 'action');
        self::assertSame(['Notify buyer'], array_column($answer['items'], 'capability'));
        self::assertSame([], $catalog->search('Notify Etsy', 'action')['items']);
        self::assertSame([], $catalog->search('warehouse', 'action')['items']);
        self::assertFalse(array_key_exists('setup', $answer['items'][0]));
    }

    public function testSetupDoesNotReadFormsOrExposeConnectionDetails(): void
    {
        $action = new class ('team.post', 'Post to team') extends StubAction implements NeedsSetupInterface {
            public bool $connected = false;
            public string $path = 'mageos_workflows/connection/index';

            public function getMissingSetup(): ?array
            {
                return $this->connected ? null : [
                    'text' => 'Private workspace name',
                    'resource' => 'connections.manage',
                    'path' => $this->path,
                ];
            }

            public function getConfigForm(): array
            {
                throw new \LogicException('Chat needs no settings or options.');
            }
        };
        $actions = ['team.post' => $action];
        $allowed = $this->catalog($actions);
        $restricted = $this->catalog($actions, ['connections.manage']);
        $result = $allowed->search('team', null);
        self::assertSame('needs_setup', $result['items'][0]['setup']);
        self::assertStringContainsString('mageos_workflows/connection/index', $result['items'][0]['admin_url']);
        self::assertStringContainsString('connection', $result['items'][0]['next_step']);
        self::assertStringNotContainsString('Private', json_encode($result, JSON_THROW_ON_ERROR));
        $item = $restricted->search('team', null)['items'][0];
        self::assertSame('ask_admin', $item['setup']);
        self::assertFalse(array_key_exists('admin_url', $item));
        self::assertFalse(array_key_exists('next_step', $item));
        $action->path = 'adminhtml/system_config/edit/section/mageos_ai/from_workflows/1';
        $item = $allowed->search('team', null)['items'][0];
        self::assertStringContainsString('AI provider', $item['next_step']);
        self::assertStringContainsString($action->path, $item['admin_url']);
        $action->path = 'adminhtml/system_config/edit/section/general';
        $item = $allowed->search('team', null)['items'][0];
        self::assertSame('needs_setup', $item['setup']);
        self::assertFalse(array_key_exists('admin_url', $item));
        self::assertFalse(array_key_exists('next_step', $item));
        $action->connected = true;
        $item = $allowed->search('team', null)['items'][0];
        self::assertSame('saved_untested', $item['setup']);
        self::assertFalse(array_key_exists('next_step', $item));
    }

    public function testCountsAllMatchesButChecksSetupOnlyForTheVisiblePage(): void
    {
        $actions = [];
        for ($i = 1; $i <= 12; $i++) {
            $code = sprintf('stock.%02d', $i);
            $actions[$code] = new class ($code, $code) extends StubAction implements NeedsSetupInterface {
                public int $calls = 0;

                public function getMissingSetup(): ?array
                {
                    $this->calls++;
                    return null;
                }
            };
        }
        $result = $this->catalog($actions)->search('stock', 'action');
        self::assertSame(12, $result['action_count']);
        self::assertCount(8, $result['items']);
        self::assertTrue($result['more']);
        self::assertSame(8, array_sum(array_column($actions, 'calls')));
    }

    /**
     * @param array<string, StubAction> $actions
     * @param string[] $deny
     */
    private function catalog(array $actions = [], array $deny = [], bool $schedules = false): Capabilities
    {
        $acl = new StubAuthorization([...$deny, 'customer.read']);
        $roles = new class implements RoleLocatorInterface {
            public function getAclRoleId()
            {
                return '5';
            }
        };
        $triggers = new class implements TriggerMetadataProviderInterface {
            public function getTriggers(): array
            {
                return [
                    new TriggerMetadata('inventory.low', 'product', 'Product Is Running Low', 'Catalog'),
                    new TriggerMetadata('inventory.source', 'product', 'Assigned to Source', 'Catalog', false),
                    new TriggerMetadata('customer.new', 'customer', 'New Customer', null),
                ];
            }
        };
        return new Capabilities(
            $triggers,
            new TriggerAvailability([], $schedules),
            new ActionPool($actions),
            new SearchWords(['inventory.low' => 'reorder, restock']),
            new RecordAccess($acl, $roles, ['customer' => 'customer.read']),
            $acl,
            new StubBackendUrl()
        );
    }
}

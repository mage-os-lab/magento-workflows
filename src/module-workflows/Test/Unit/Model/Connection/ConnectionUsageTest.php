<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Connection;

use Magento\Framework\App\ResourceConnection;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Model\Action\AbstractAction;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Model\Connection\ConnectionTypePool;
use MageOS\Workflows\Model\Connection\ConnectionUsage;
use MageOS\Workflows\Model\Validation\Check\ConnectionCheck;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationSubject;
use MageOS\Workflows\Test\Unit\Stub\ConnectionStoreStub;
use MageOS\Workflows\Test\Unit\Stub\StubConnectionType;
use PHPUnit\Framework\TestCase;

class ConnectionUsageTest extends TestCase
{
    private ConnectionStoreStub $store;
    private ConnectionUsage $usage;
    private int $formsBuilt = 0;

    public function setUp(): void
    {
        $action = new class (function (): void {
            $this->formsBuilt++;
        }) extends AbstractAction {
            public function __construct(private readonly \Closure $onForm)
            {
            }

            public function getCode(): string
            {
                return 'notify.chat';
            }

            public function getLabel(): string
            {
                return 'Chat';
            }

            public function getGroup(): string
            {
                return 'Notify';
            }

            public function getConfigForm(): array
            {
                ($this->onForm)();
                return [
                    ['name' => 'channel', 'type' => 'select', 'connection' => 'chat'],
                    ['name' => 'auth_type', 'type' => 'select', 'default' => 'none'],
                    [
                        'name' => 'auth_secret',
                        'type' => 'secret',
                        'stores' => 'name',
                        'depends' => ['auth_type' => ['bearer']],
                    ],
                ];
            }

            public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
            {
                return ActionResult::success();
            }
        };
        $this->store = new ConnectionStoreStub();
        $this->usage = new ConnectionUsage(
            new class extends ResourceConnection {
                public function __construct()
                {
                }
            },
            new ActionPool(['notify.chat' => $action])
        );
    }

    public function testFindsEveryWayToNameAConnection(): void
    {
        $this->assertSame(
            ['erp.key', 'sign-it', 'Team', 'basic'],
            $this->usage->getNamesIn($this->definition([
                'channel' => 'Team/C123',
                'auth_type' => 'bearer',
                'auth_secret' => 'basic',
                'text' => '{{ secrets.erp.key }} and {{secrets.sign-it | upper}}',
            ]))
        );
    }

    /**
     * Removing the account would break the workflow once the package is back
     */
    public function testTheConnectionOfAnIncomingMessageIsAlsoInUse(): void
    {
        $definition = '{"trigger_config":{"connection":"Warehouse"},"steps":{}}';
        $this->assertSame(['Warehouse'], $this->usage->getNamesIn($definition));
        $this->assertSame([], $this->usage->getNamesIn('{"trigger_config":{"connection":[]}}'));
    }

    public function testAStepWhosePackageIsOffStillUsesItsAccount(): void
    {
        $definition = str_replace('notify.chat', 'notify.fax', $this->definition(['line' => 'Team/C1', 'text' => 'Hi']));

        $this->assertSame(['Team'], $this->usage->getNamesIn($definition));
    }

    public function testManyWorkflowsNeedTheFormOfAStepOnlyOnce(): void
    {
        $this->usage->getNamesIn($this->definition(['channel' => 'Team/C1']));
        $this->assertSame(['Other'], $this->usage->getNamesIn($this->definition(['channel' => 'Other/C1'])));
        $this->assertSame(1, $this->formsBuilt);
    }

    public function testIgnoresHiddenSettingsAndBrokenDefinitions(): void
    {
        $this->assertSame([], $this->usage->getNamesIn($this->definition(['auth_secret' => 'old'])));
        $this->assertSame([], $this->usage->getNamesIn('{"steps": "x"}'));
        $this->assertSame([], $this->usage->getNamesIn(''));
    }

    public function testMissingConnectionsKeepAWorkflowFromBeingSwitchedOn(): void
    {
        $this->store->save('Team', 'chat', 'good');
        $this->store->save('Other', '', 'x');
        $settings = ['auth_type' => 'bearer', 'auth_secret' => 'Other'];

        $this->assertSame([], $this->findings(['channel' => 'Team/C1'] + $settings));
        $this->assertSame(
            ['The Chat account "Other" is not connected. Connect it again under Marketing > Automation > Connections.'],
            $this->findings(['channel' => 'Other/C1'] + $settings)
        );
        $this->assertSame(
            ['There is no password or key "Team". Choose another one or add it again.'],
            $this->findings(['auth_type' => 'bearer', 'auth_secret' => 'Team'])
        );
        $this->assertSame([], $this->findings(['channel' => 'Gone/C1'], false));
    }

    /**
     * @param array<string, string> $config
     * @return string[]
     */
    private function findings(array $config, bool $enabled = true): array
    {
        $check = new ConnectionCheck(
            $this->usage,
            $this->store,
            new ConnectionTypePool(['chat' => new StubConnectionType()])
        );
        return array_map(
            static fn ($message): string => $message->getMessage(),
            $check->check(
                new ValidationSubject($this->definition($config), null, null, null, null, null, $enabled),
                new ValidationContext()
            )
        );
    }

    /**
     * @param array<string, string> $config
     */
    private function definition(array $config): string
    {
        return (string) json_encode(['schema' => 5, 'entry' => 'a', 'steps' => [
            'a' => ['type' => 'action', 'action' => 'notify.chat', 'config' => $config, 'next' => null],
        ]]);
    }
}

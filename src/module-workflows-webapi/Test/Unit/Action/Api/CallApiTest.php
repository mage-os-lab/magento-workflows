<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsWebapi\Test\Unit\Action\Api;

use MageOS\WorkflowsWebapi\Action\Api\CallApi;
use MageOS\WorkflowsWebapi\Model\ApiCaller;
use MageOS\WorkflowsWebapi\Model\MutationJournal;
use MageOS\WorkflowsWebapi\Model\Route;
use MageOS\WorkflowsWebapi\Model\Routes;
use MageOS\WorkflowsWebapi\Test\Unit\Stub\IntegrationsStub;
use MageOS\WorkflowsWebapi\Test\Unit\Stub\WebapiConfigStub;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Model\Action\StoreScope;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Test\Unit\Stub\FakeOnceGuard;
use MageOS\Workflows\Test\Unit\Stub\StubStores;
use MageOS\Workflows\Test\Unit\Stub\StubVariableResolver;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use Magento\Framework\DB\Adapter\DeadlockException;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

class CallApiTest extends TestCase
{
    private const COMMENT = [
        'route' => 'POST /V1/orders/:id/comments',
        'params' => 'id = 5',
        'body' => '{"statusHistory": {"comment": "Hi"}}',
        'integration_id' => '1',
    ];

    private const READ = ['route' => 'GET /V1/orders', 'integration_id' => '1'];

    private ApiCaller $caller;
    private CallApi $action;

    public function setUp(): void
    {
        $this->caller = new class extends ApiCaller {
            /** @var array<int, array<string, mixed>> */
            public array $calls = [];
            public mixed $answer = ['total_count' => 3];

            public function __construct()
            {
            }

            public function call(Route $route, int $integrationId, array $values, array $data, int $storeId): mixed
            {
                $this->calls[] = [$route->getName(), $integrationId, $values, $data, $storeId];
                return $this->answer instanceof \Throwable ? throw $this->answer : $this->answer;
            }
        };
        $this->action = new CallApi(
            new Routes(new WebapiConfigStub()),
            new IntegrationsStub(),
            $this->caller,
            new StoreScope(new StubStores()),
            new FakeOnceGuard(),
            new class extends MutationJournal {
                private array $results = [];

                public function __construct()
                {
                }

                public function record(string $key, callable $call): ActionResultInterface
                {
                    return $this->results[$key] = $call();
                }

                public function recover(string $key): ActionResultInterface
                {
                    return $this->results[$key] ?? ActionResult::failure('Unknown outcome');
                }
            },
            new NullLogger()
        );
    }

    public function testVariablesOnlyFillThePayloadAndAddressValues(): void
    {
        $config = [
            'integration_id' => '1{{ trigger.id }}',
            'route' => 'GET /V1/{{ trigger.id }}',
            'allow_full_access' => '{{ trigger.id }}',
            'params' => 'id = {{ trigger.id }}',
        ];
        $ctx = new ExecutionContext(new WorkflowExecutionStub(), ['id' => 1]);
        $resolved = (new StubVariableResolver())->resolveActionConfig($this->action, $config, $ctx);
        $this->assertSame(array_replace($config, ['params' => 'id = 1']), $resolved);
        $this->assertTrue($this->execute(['integration_id' => $resolved['integration_id']] + self::READ)->isFailure());
        $this->assertSame([], $this->caller->calls);
    }

    public function testOnlyPathValuesInRouteOrderOverrideTheBody(): void
    {
        $route = new Route('PUT', '/V1/configurable-products/:sku/options/:id', 'Options', 'save', []);
        $this->assertSame(
            ['sku' => 'parent', 'id' => '5'],
            $route->pathParameters(['id' => '5', 'sku' => 'parent', 'filter' => 'extra'])
        );
    }

    public function testACallSendsValuesAndData(): void
    {
        $result = $this->execute(['store_id' => '2'] + self::COMMENT);

        $this->assertSame(['total_count' => 3], $result->getOutput()['response']);
        $this->assertSame(
            [['POST /V1/orders/:id/comments', 1, ['id' => '5'], ['statusHistory' => ['comment' => 'Hi']], 2]],
            $this->caller->calls
        );
    }

    public function testFiltersCanBeNested(): void
    {
        $this->execute(self::READ + [
            'params' => "searchCriteria[pageSize] = 10\n\n"
                . "searchCriteria[filterGroups][0][filters][0][value] = a=b&c",
        ]);

        $this->assertSame(
            ['searchCriteria' => [
                'pageSize' => '10',
                'filterGroups' => [['filters' => [['value' => 'a=b&c']]]],
            ]],
            $this->caller->calls[0][2]
        );
    }

    public function testMistakesAreExplainedAndNothingIsCalled(): void
    {
        $mistakes = [
            '"API call" is empty' => ['route' => ''],
            'Workflows can\'t use' => ['route' => 'GET /V1/customers/me'],
            'can\'t use the API call "POST /V1/integration' => ['route' => 'POST /V1/integration/admin/token'],
            'can\'t use the API call "POST /V1/workflows"' => ['route' => 'POST /V1/workflows'],
            'doesn\'t exist or isn\'t active' => ['integration_id' => '9'],
            'may do everything' => ['integration_id' => '2'],
            'It needs the permission Magento_Sales::comment' => ['integration_id' => '3'],
            'Add a value for "id"' => ['params' => 'id = '],
            'Write "name = value"' => ['params' => '5'],
            '"id" has two values' => ['params' => "id = 5\nid = 6"],
            'not valid JSON' => ['body' => '{"a":'],
            'A GET call can\'t send data' => ['route' => 'GET /V1/orders'],
        ];
        foreach ($mistakes as $message => $config) {
            $result = $this->execute($config + self::COMMENT);

            $this->assertStringContainsString($message, (string)$result->getError());
            $this->assertFalse($result->isRetryable());
        }
        $this->assertSame([], $this->caller->calls);
    }

    public function testAnIntegrationWithFullAccessNeedsConsent(): void
    {
        $this->assertTrue($this->execute(['integration_id' => '2'] + self::COMMENT)->isFailure());
        $this->assertTrue(
            $this->execute(['integration_id' => '2', 'allow_full_access' => '1'] + self::COMMENT)->isSuccess()
        );
    }

    public function testASavingCallRunsOnlyOncePerStep(): void
    {
        $first = $this->execute(self::COMMENT);
        $this->caller->answer = false;
        $this->assertSame(['response' => ['total_count' => 3]], $first->getOutput());
        $this->assertSame($first->getOutput(), $this->execute(self::COMMENT)->getOutput());
        $this->assertCount(1, $this->caller->calls);

        $this->execute(self::READ);
        $this->execute(self::READ);
        $this->assertCount(3, $this->caller->calls);
    }

    public function testOnlyReadsRetryDatabaseErrors(): void
    {
        $this->caller->answer = new LocalizedException(__('Could not save.'), new DeadlockException('SQLSTATE'));
        $result = $this->execute(self::COMMENT);
        $this->assertFalse($result->isRetryable());
        $this->assertTrue($this->execute(self::READ)->isRetryable());
        $this->assertStringNotContainsString('SQLSTATE', (string)$result->getError());

        $this->caller->answer = true;
        $this->assertTrue($this->execute(self::COMMENT)->isFailure());
        $this->assertCount(2, $this->caller->calls);
    }

    public function testInternalErrorsStayInternal(): void
    {
        $this->caller->answer = new \TypeError('secret detail');
        $result = $this->execute(self::COMMENT);

        $this->assertTrue($result->isFailure());
        $this->assertFalse($result->isRetryable());
        $this->assertStringNotContainsString('secret detail', (string)$result->getError());

        $this->caller->answer = new LocalizedException(__('The order is closed.'));
        $this->assertSame('The order is closed.', $this->execute(self::READ)->getError());
    }

    public function testLongAnswersAreNotKept(): void
    {
        $this->caller->answer = str_repeat('x', 300000);

        $this->assertStringContainsString('too long', (string)$this->execute(self::READ)->getError());
        $saved = $this->execute(self::COMMENT);
        $this->assertTrue($saved->isSuccess());
        $this->assertSame(['response' => null, 'truncated' => true], $saved->getOutput());
    }

    public function testTheTestModeCallsNothing(): void
    {
        $result = $this->action->simulate($this->ctx(), ['params' => 'id = a/b'] + self::COMMENT);

        $this->assertSame('Call POST /V1/orders/a%2Fb/comments as "Orders"', $result->getOutput()['would']);
        $this->assertSame([], $this->caller->calls);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function execute(array $config): ActionResultInterface
    {
        return $this->action->execute($this->ctx(), $config);
    }

    private function ctx(): ExecutionContext
    {
        return new ExecutionContext(new WorkflowExecutionStub(entityId: 5));
    }
}

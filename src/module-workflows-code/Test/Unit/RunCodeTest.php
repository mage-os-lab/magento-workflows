<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCode\Test\Unit;

use Magento\Framework\Authorization\RoleLocatorInterface;
use MageOS\Workflows\Model\Engine\LoopItems;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationSubject;
use MageOS\Workflows\Test\Unit\Stub\StubAuthorization;
use MageOS\Workflows\Test\Unit\Stub\StubScopeConfig;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use MageOS\WorkflowsCode\Action\RunCode;
use MageOS\WorkflowsCode\Model\Contract;
use MageOS\WorkflowsCode\Model\ScriptAccess;
use MageOS\WorkflowsCode\Model\ScriptCheck;
use MageOS\WorkflowsCode\Model\ScriptException;
use MageOS\WorkflowsCode\Model\Worker;
use PHPUnit\Framework\TestCase;

class RunCodeTest extends TestCase
{
    private const CONFIG = [
        'inputs' => '{"amount":"trigger.total","count":"steps.find.count","label":"workflow.name"}',
        'outputs' => '{"free":"boolean","amount":"number","skus":"string[]","rows":[{"sku":"string","qty":"integer"}]}',
        'code' => 'export default input => ({})',
    ];
    private const OUTPUT = [
        'free' => false, 'amount' => 3.25, 'skus' => ['ABC'], 'rows' => [['sku' => 'ABC', 'qty' => 2]],
    ];

    private RecordingWorker $worker;
    private ScriptAccess $access;
    private Contract $contract;
    private ExecutionContext $context;
    private RunCode $action;

    public function setUp(): void
    {
        $this->worker = new RecordingWorker();
        $this->access = $this->permission(true);
        $this->contract = new Contract(new LoopItems(new StubScopeConfig()));
        $this->context = new ExecutionContext(
            new WorkflowExecutionStub(),
            ['total' => 3.25, 'other' => 'private'], ['find' => ['count' => 1]], ['name' => 'Shipment', 'root' => 'root']
        );
        $this->action = new RunCode($this->contract, $this->worker, $this->access);
        $this->worker->output = self::OUTPUT;
    }

    private function permission(bool $allow): ScriptAccess
    {
        $role = new class implements RoleLocatorInterface {
            public function getAclRoleId(): string
            {
                return '9';
            }
        };
        return new ScriptAccess($role, new StubAuthorization($allow ? [] : [ScriptAccess::RESOURCE]));
    }

    public function testOnlySelectedValuesArePassedAndNativeTypesSurvive(): void
    {
        $result = $this->action->execute($this->context, self::CONFIG);
        $this->assertSame(self::OUTPUT + ['console' => "one\ntwo"], $result->getOutput());
        $this->assertSame(['amount' => 3.25, 'count' => 1, 'label' => 'Shipment'], $this->worker->input);
        $this->assertSame(self::CONFIG['code'], $this->worker->source);
        $preview = $this->action->simulate($this->context, self::CONFIG);
        $this->assertTrue($preview->getOutput()['simulated']);
        $this->assertSame(self::OUTPUT['rows'], $preview->getOutput()['rows']);
    }

    public function testDownstreamStepsKnowTheFieldsWithoutRunningTheScript(): void
    {
        $this->assertSame(
            ['free', 'amount', 'skus', 'rows', 'console'],
            array_keys($this->action->getConfiguredOutputFields(self::CONFIG))
        );
        $this->assertSame(
            ['skus' => [], 'rows' => ['sku', 'qty']],
            $this->action->getConfiguredLists(self::CONFIG)
        );
        $this->assertSame([], $this->action->getConfiguredLists(['outputs' => '{']));
        $this->assertSame(0, $this->worker->requests);
    }

    public function testNoScriptOrFieldMappingsAreSentForAiAuthoring(): void
    {
        $fields = $this->action->getConfigForm();
        $this->assertSame(['inputs', 'outputs', 'code'], array_column($fields, 'name'));
        $this->assertSame([true, true, true], array_column($fields, 'local_only'));
        $this->assertSame(['literal', 'literal', 'literal'], array_values($this->action->getConfigFieldTypes()));
    }

    public function testAuthorizationStopsExecutionSimulationAndPreviewValidationBeforeStartingTheWorker(): void
    {
        $access = $this->permission(false);
        $action = new RunCode($this->contract, $this->worker, $access);
        $this->assertTrue($action->execute($this->context, self::CONFIG)->isFailure());
        $this->assertTrue($action->simulate($this->context, self::CONFIG)->isFailure());
        $check = new ScriptCheck($this->contract, $access, $this->worker);
        $messages = $check->check($this->subject(), new ValidationContext(dryRun: true));
        $this->assertSame('ACTION_UNAUTHORIZED', $messages[0]->getCode());
        $this->assertSame(0, $this->worker->requests);
    }

    public function testInputsMustBeNamedSpecificPathsAndCannotReadStoredKeysOrTheWholeRun(): void
    {
        foreach ([
            '{"secret":"secrets.key"}', '{"any":"trigger"}', '{"x":"workflow.root"}', '{"x":"steps.find"}',
            '{"x":"{{ trigger.total }}"}', '{"x":["trigger.total"]}', '[]', '{}x', 'bad', 1, null,
            '{"constructor":"trigger.total"}', str_repeat('x', 5001),
        ] as $inputs) {
            $failed = $this->action->execute($this->context, ['inputs' => $inputs] + self::CONFIG);
            $this->assertTrue($failed->isFailure());
            $this->assertFalse($failed->isRetryable());
        }
        $this->assertSame(0, $this->worker->requests);
    }

    public function testRowsCannotSupplyTheTargetOfAnActionInALoop(): void
    {
        foreach (['record_type', 'product_id', 'customer_id', 'company_id', 'quote_id', 'order_id'] as $name) {
            $config = ['outputs' => json_encode(['rows' => [[$name => 'integer']]])] + self::CONFIG;
            $this->assertTrue(isset($this->action->findConfigProblems($config)['outputs']));
            $this->assertTrue($this->action->execute($this->context, $config)->isFailure());
        }
        $this->assertSame(0, $this->worker->requests);
    }

    public function testReturnTypesAndNamesAreExactIncludingEveryRow(): void
    {
        foreach ([
            [], ['extra' => 5] + self::OUTPUT, ['amount' => '3.25'] + self::OUTPUT,
            ['free' => 0] + self::OUTPUT, ['skus' => ['A', 1]] + self::OUTPUT,
            ['rows' => [['sku' => 'A', 'qty' => 1.5]]] + self::OUTPUT,
            ['rows' => [['sku' => 'A', 'qty' => 2, 'extra' => 3]]] + self::OUTPUT,
            ['rows' => [['sku' => 'A']]] + self::OUTPUT, ['rows' => ['bad']] + self::OUTPUT,
        ] as $values) {
            $this->worker->output = $values;
            $result = $this->action->execute($this->context, self::CONFIG);
            $this->assertTrue($result->isFailure());
            $this->assertSame([], $result->getOutput());
        }
        $this->worker->output = ['skus' => [], 'rows' => []] + self::OUTPUT;
        $this->assertTrue($this->action->execute($this->context, self::CONFIG)->isSuccess());
    }

    public function testADeclarationMustHaveNamedResultsAndFlatColumns(): void
    {
        foreach (['{}', '{"a":"date"}', '{"a":{"0":{"label":"string"}}}', '{"a":"string[][]"}', '{"a":[{}]}', '{"a":[{"b":"string[]"}]}',
            '{"bad name":"number"}', '{"simulated":"boolean"}', '{"console":"string"}', '[]', ['x'], null] as $outputs) {
            $config = ['outputs' => $outputs] + self::CONFIG;
            $this->assertTrue(isset($this->action->findConfigProblems($config)['outputs']));
        }
        $this->assertTrue(isset($this->action->findConfigProblems(['code' => []] + self::CONFIG)['code']));
        $this->worker->ready = false;
        $this->assertTrue(isset($this->action->findConfigProblems(self::CONFIG)['code']));
        $this->assertSame(ScriptAccess::RESOURCE, $this->action->getMissingSetup()['resource']);
        $this->assertSame(0, $this->worker->requests);
    }

    public function testActivationCompilesOnceAndRejectsFutureResultsAndLoopBodies(): void
    {
        $check = new ScriptCheck($this->contract, $this->access, $this->worker);
        $context = new ValidationContext();
        $this->assertSame([], $check->check($this->subject(), new ValidationContext(dryRun: true)));
        $this->assertSame(0, $this->worker->requests);
        $this->assertSame([], $check->check($this->subject(), $context));
        $this->assertSame(1, $this->worker->requests);
        $this->assertSame('CODE_IN_LOOP', $check->check($this->subject(loop: true), $context)[0]->getCode());
        $this->assertSame('CODE_INPUT', $check->check($this->subject('steps.later.value'), $context)[0]->getCode());
        $this->assertSame(1, $this->worker->requests);
        $this->worker->syntaxError = true;
        $this->assertSame('CODE_SYNTAX', $check->check($this->subject(), $context)[0]->getCode());
        $this->assertSame(2, $this->worker->requests);
    }

    private function subject(string $input = 'steps.find.count', bool $loop = false): ValidationSubject
    {
        $config = ['inputs' => json_encode(['value' => $input])] + self::CONFIG;
        $steps = [
            'find' => ['type' => 'action', 'action' => 'data.find_orders', 'config' => [], 'next' => $loop ? 'each' : 'js'],
            'js' => ['type' => 'action', 'action' => RunCode::CODE, 'config' => $config, 'next' => $loop ? null : 'later'],
            'later' => ['type' => 'stop'],
        ];
        if ($loop) {
            $steps['each'] = ['type' => 'foreach', 'list' => 'steps.find.items', 'body' => 'js', 'next' => 'later'];
        }
        return new ValidationSubject(json_encode(['schema' => 5, 'entry' => 'find', 'steps' => $steps]), enabled: true);
    }
}

class RecordingWorker extends Worker
{
    public int $requests = 0;
    public array $input = [];
    public string $source = '';
    public array $output = [];
    public bool $ready = true;
    public bool $syntaxError = false;

    public function __construct()
    {
    }

    public function isAvailable(): bool
    {
        return $this->ready;
    }

    public function check(string $source): void
    {
        $this->requests++;
        if ($this->syntaxError) {
            throw ScriptException::forReason('syntax');
        }
    }

    public function run(string $source, array $input): array
    {
        $this->requests++;
        $this->input = $input;
        $this->source = $source;
        return ['output' => $this->output, 'logs' => ['one', 'two']];
    }
}

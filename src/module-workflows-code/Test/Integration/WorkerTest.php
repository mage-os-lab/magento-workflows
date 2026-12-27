<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCode\Test\Integration;

use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Filesystem\Driver\File;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\WorkflowsCode\Model\ScriptException;
use MageOS\WorkflowsCode\Model\Worker;
use PHPUnit\Framework\TestCase;

class WorkerTest extends TestCase
{
    private function worker(string $path): Worker
    {
        $om = Bootstrap::getObjectManager();
        // A test shop may already set the node path via an environment override.
        $deployment = new class ($path) extends DeploymentConfig {
            public function __construct(private readonly string $path)
            {
            }

            public function get($key = null, $defaultValue = null)
            {
                return $key === 'workflows/javascript/node' ? $this->path : $defaultValue;
            }
        };
        return new Worker($deployment, $om->get(File::class));
    }

    private function installed(): Worker
    {
        $node = getenv('WORKFLOWS_TEST_NODE');
        if (!$node) {
            self::markTestSkipped('Set WORKFLOWS_TEST_NODE after installing the optional JavaScript runner.');
        }
        $worker = $this->worker($node);
        self::assertTrue($worker->isAvailable());
        return $worker;
    }

    public function testTheDeploymentMustSelectAnAbsoluteExecutable(): void
    {
        foreach (['', 'node', '/missing/worker'] as $path) {
            self::assertFalse($this->worker($path)->isAvailable());
        }
        $this->expectException(ScriptException::class);
        $this->expectExceptionMessage('administrator');
        $this->worker('')->run('export default () => ({})', []);
    }

    public function testCompileDoesNotExecuteTheModuleAndRunUsesOnlyItsInput(): void
    {
        $worker = $this->installed();
        $worker->check('throw new Error(); export default () => ({})');
        $source = <<<'JS'
export default function main(input) {
    console.log("Units", input.rows.length);
    return { label: input.label, sum: input.rows.reduce((total, row) => total + row.qty, 0) };
}
JS;
        $label = 'Gift "A" & {{ trigger.note }} 🌼';
        $worker->check($source);
        $result = $worker->run($source, ['label' => $label, 'rows' => [['qty' => 3], ['qty' => 2]]]);
        self::assertSame(['output' => ['label' => $label, 'sum' => 5], 'logs' => ['Units 2']], $result);
    }

    public function testFailureDoesNotIncludeTheSourceLogOrRecord(): void
    {
        $worker = $this->installed();
        try {
            $worker->run('export default input => { console.log(input); throw new Error(input.label); }', [
                'label' => 'Private order note',
            ]);
            self::fail('A failed transformation cannot be successful.');
        } catch (ScriptException $e) {
            self::assertStringNotContainsString('Private order note', $e->getMessage());
            self::assertStringNotContainsString('console.log', $e->getMessage());
            self::assertNull($e->getPrevious());
        }
    }

    public function testInvalidSourceAndOversizedInputOrOutputStopTheStep(): void
    {
        $worker = $this->installed();
        foreach ([
            ['check', 'export default (', [], 'syntax'],
            ['check', str_repeat('a', 50001), [], '50,000'],
            ['run', 'export default () => ({})', ['rows' => str_repeat('a', 262145)], '256 KB'],
            ['run', 'export default () => ({ rows: {} })', [], 'declared fields'],
            ['run', 'export default () => ({ rows: {0: "a"} })', [], 'declared fields'],
            ['run', 'export default () => ({ value: "b".repeat(50001) })', [], '50,000'],
        ] as [$operation, $source, $data, $expected]) {
            try {
                if ($operation === 'check') {
                    $worker->check($source);
                } else {
                    $worker->run($source, $data);
                }
                self::fail('Expected a bounded failure.');
            } catch (ScriptException $e) {
                self::assertStringContainsString($expected, $e->getMessage());
            }
        }
    }
}

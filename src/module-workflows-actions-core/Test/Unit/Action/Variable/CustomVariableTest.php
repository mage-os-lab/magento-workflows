<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsActionsCore\Test\Unit\Action\Variable;

use Magento\Variable\Model\ResourceModel\Variable as VariableResource;
use Magento\Variable\Model\Variable;
use Magento\Variable\Model\VariableFactory;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Model\Action\StoreScope;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Test\Unit\Stub\StubStores;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use MageOS\WorkflowsActionsCore\Action\Variable\ClearCustomVariable;
use MageOS\WorkflowsActionsCore\Action\Variable\SetCustomVariable;
use MageOS\WorkflowsActionsCore\Model\CustomVariables;
use PHPUnit\Framework\TestCase;

class CustomVariableTest extends TestCase
{
    private VariableResource $table;
    private SetCustomVariable $set;
    private ClearCustomVariable $clear;

    public function setUp(): void
    {
        $this->table = new class extends VariableResource {
            /** @var array<int, array{0: string|null, 1: string|null}> store ID => text, HTML */
            public array $values = [0 => ['Old', null]];

            public function __construct()
            {
            }

            public function loadByCode(Variable $object, $code)
            {
                if ($code !== 'note') {
                    return $this;
                }
                [$text, $html] = $this->values[0] ?? [null, null];
                // Magento finds the value of a store view only next to a common one
                $own = isset($this->values[0]) ? $this->values[$object->getStoreId()] ?? null : null;
                [$ownText, $ownHtml] = $own ?? [null, null];
                $object->setData([
                    'variable_id' => 7,
                    'plain_value' => $ownText ?? $text,
                    'html_value' => $ownHtml ?? $html,
                    'store_plain_value' => $ownText,
                    'store_html_value' => $ownHtml,
                ]);
                return $this;
            }

            public function save($object)
            {
                $this->values[$object->getStoreId()] = [$object->getData('plain_value'), $object->getData('html_value')];
                if ($object->getData('use_default_value')) {
                    unset($this->values[$object->getStoreId()]);
                }
                return $this;
            }
        };
        $factory = new class extends VariableFactory {
            public function __construct()
            {
            }

            public function create(array $data = [])
            {
                $variable = (new \ReflectionClass(Variable::class))->newInstanceWithoutConstructor();
                return $variable->setIdFieldName('variable_id');
            }
        };
        $variables = new CustomVariables($factory, $this->table, new StubStores());
        $scope = new StoreScope(new StubStores());
        $this->set = new SetCustomVariable($variables, $scope);
        $this->clear = new ClearCustomVariable($variables, $scope);
    }

    public function testAValueIsSetForAllOrOneStoreView(): void
    {
        $result = $this->set(['value' => 'New']);
        $this->assertSame(['code' => 'note', 'value' => 'New', 'previous_value' => 'Old'], $result->getOutput());

        $this->set(['value' => 'Neu', 'store_id' => '2']);
        $this->assertSame([0 => ['New', null], 2 => ['Neu', null]], $this->table->values);
        $this->assertSame('skipped', $this->set(['value' => 'Neu', 'store_id' => '2'])->getStatus());
        // the same text as the common one is still a value of its own
        $this->assertTrue($this->set(['value' => 'New', 'store_id' => '1'])->isSuccess());
        $this->assertSame(['New', null], $this->table->values[1]);
    }

    public function testAnHtmlValueShowsTheNewTextButNeverItsTags(): void
    {
        $this->table->values = [0 => ['Old', '<b>Old</b>']];

        $this->set(['value' => 'Hi <script>']);

        $this->assertSame([0 => ['Hi <script>', 'Hi &lt;script&gt;']], $this->table->values);
    }

    public function testClearingFallsBackToTheCommonValue(): void
    {
        $this->table->values[2] = ['Neu', null];

        $this->assertSame('Neu', $this->clear(['store_id' => '2'])->getOutput()['previous_value']);
        $this->assertSame([0 => ['Old', null]], $this->table->values);
        $this->assertSame('skipped', $this->clear(['store_id' => '2'])->getStatus());
    }

    public function testClearingForAllStoreViewsLeavesAnEmptyVariable(): void
    {
        $this->table->values[2] = ['Neu', null];

        $this->assertTrue($this->clear([])->isSuccess());
        $this->assertSame([0 => ['', '']], $this->table->values);
        $this->assertSame('skipped', $this->clear([])->getStatus());

        $this->set(['value' => 'Neu', 'store_id' => '2']);
        $this->assertSame('Neu', $this->clear(['store_id' => '2'])->getOutput()['previous_value']);
    }

    public function testMistakesChangeNothing(): void
    {
        foreach ([$this->set(['value' => '']), $this->set(['code' => 'x', 'value' => 'a']), $this->clear(['code' => 'x'])] as $result) {
            $this->assertTrue($result->isFailure());
            $this->assertFalse($result->isRetryable());
        }
        $this->set->simulate($this->ctx(), ['code' => 'note', 'value' => 'New']);
        $this->clear->simulate($this->ctx(), ['code' => 'note']);
        $this->assertSame([0 => ['Old', null]], $this->table->values);
    }

    /**
     * @param array<string, string> $config
     */
    private function set(array $config): ActionResultInterface
    {
        return $this->set->execute($this->ctx(), $config + ['code' => 'note']);
    }

    /**
     * @param array<string, string> $config
     */
    private function clear(array $config): ActionResultInterface
    {
        return $this->clear->execute($this->ctx(), $config + ['code' => 'note']);
    }

    private function ctx(): ExecutionContext
    {
        return new ExecutionContext(new WorkflowExecutionStub(entityId: 1));
    }
}

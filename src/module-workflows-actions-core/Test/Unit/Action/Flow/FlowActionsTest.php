<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsActionsCore\Test\Unit\Action\Flow;

use MageOS\Workflows\Api\ActionInterface;
use MageOS\Workflows\Api\EndsRunInterface;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Model\Math\Decimal;
use MageOS\Workflows\Model\Math\Expression;
use MageOS\Workflows\Model\Text\ShopFormats;
use MageOS\Workflows\Test\Unit\Stub\StubScopeConfig;
use MageOS\Workflows\Test\Unit\Stub\StubStores;
use MageOS\Workflows\Test\Unit\Stub\StubTimezone;
use MageOS\Workflows\Test\Unit\Stub\StubVariableResolver;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use MageOS\WorkflowsActionsCore\Action\Flow\Calculate;
use MageOS\WorkflowsActionsCore\Action\Flow\Count;
use MageOS\WorkflowsActionsCore\Action\Flow\Fail;
use MageOS\WorkflowsActionsCore\Action\Flow\Log;
use MageOS\WorkflowsActionsCore\Action\Flow\Sum;
use PHPUnit\Framework\TestCase;

class FlowActionsTest extends TestCase
{
    private function runAction(ActionInterface $action, array $config): array
    {
        $ctx = new ExecutionContext(new WorkflowExecutionStub('u', 1, 1), [
            'total' => '39.0000',
            'discount' => '-4.0000',
            'name' => '5) + (O"Neil\\',
            'paid' => null,
            'items' => [['row_total' => '34.0000'], ['row_total' => '0.1'], ['row_total' => null], ['row_total' => 0.2]],
            'numbers' => ['1', 2],
            'texts' => ['x'],
            'bought' => [
                ['item_id' => '7', 'parent_item_id' => null, 'sku' => 'M-RED', 'qty_ordered' => '2.0000'],
                ['item_id' => '8', 'parent_item_id' => '7', 'sku' => 'M-RED', 'qty_ordered' => '2.0000'],
                ['item_id' => '9', 'parent_item_id' => null, 'sku' => 'BAG', 'qty_ordered' => '1.0000'],
            ],
        ]);
        $config = (new StubVariableResolver())->resolveActionConfig($action, $config, $ctx);
        $result = $action->execute($ctx, $config);
        return $result->isFailure() ? ['error' => $result->getError()] : $result->getOutput();
    }

    private function calculate(string $expression, mixed $decimals = null): array
    {
        return $this->runAction(
            new Calculate(
                new Expression(new Decimal()),
                new Decimal(),
                new ShopFormats(new StubTimezone(), new StubScopeConfig(), new StubStores())
            ),
            ['expression' => $expression, 'decimals' => $decimals]
        );
    }

    public function testCalculate(): void
    {
        $this->assertSame(['value' => '3.9'], $this->calculate('{{ trigger.total }} * 10%'));
        $this->assertSame(['value' => '3.90'], $this->calculate('{{ trigger.total }} * 10%', '2'));
        $this->assertSame(['value' => '43'], $this->calculate('{{ trigger.total }} - {{ trigger.discount }}'));
        $this->assertSame(['value' => '39'], $this->calculate('{{ trigger.total }} + {{ trigger.paid | default: 0 }}'));
        $this->assertSame(['value' => '1'], $this->calculate('if("{{ trigger.name }}" = "x", 0, 1)'));
        $this->assertStringContainsString('empty', $this->calculate('{{ trigger.total }} + {{ trigger.paid }}')['error']);
    }

    public function testACustomersNameIsNeverPartOfTheCalculation(): void
    {
        $this->assertStringContainsString('is not a number', $this->calculate('(1 + {{ trigger.name }})')['error']);
        $this->assertSame(
            ['value' => '5) + (O"Neil\\'],
            $this->calculate('if({{ trigger.name }} = "x", 1, {{ trigger.name }})')
        );
    }

    public function testCountAndSum(): void
    {
        $this->assertSame(['count' => 4], $this->runAction(new Count(), ['list' => 'trigger.items']));
        $this->assertSame(['count' => 0], $this->runAction(new Count(), ['list' => 'trigger.gone']));
        $this->assertSame(['error' => 'Choose a list.'], $this->runAction(new Count(), []));
        // 0 would look like a result
        $this->assertSame(
            ['error' => '"trigger.total" is not a list.'],
            $this->runAction(new Count(), ['list' => 'trigger.total'])
        );

        $sum = new Sum(new Decimal());
        $this->assertSame(
            ['sum' => '34.3', 'count' => 4],
            $this->runAction($sum, ['list' => 'trigger.items', 'field' => 'row_total'])
        );
        $this->assertSame(['sum' => '3', 'count' => 2], $this->runAction($sum, ['list' => 'trigger.numbers']));
        $this->assertSame(['sum' => '0', 'count' => 0], $this->runAction($sum, ['list' => 'trigger.gone']));
        $this->assertSame(
            ['error' => 'Choose which field of the entries to add up.'],
            $this->runAction($sum, ['list' => 'trigger.items'])
        );
        $this->assertStringContainsString(
            'Entry 1',
            $this->runAction($sum, ['list' => 'trigger.texts'])['error']
        );
    }

    /**
     * Magento has two rows for a configurable product, the customer bought one
     */
    public function testAVariantIsNotCountedTwice(): void
    {
        $this->assertSame(['count' => 2], $this->runAction(new Count(), ['list' => 'trigger.bought']));
        $this->assertSame(
            ['sum' => '3', 'count' => 2],
            $this->runAction(new Sum(new Decimal()), ['list' => 'trigger.bought', 'field' => 'qty_ordered'])
        );
        $this->assertSame(['message' => 'M-RED BAG '], $this->runAction(new Log(), [
            'message' => '{% for i in trigger.bought %}{{ i.sku }} {% endfor %}',
        ]));
    }

    public function testLogAndFail(): void
    {
        $this->assertSame(['message' => 'Total: 39'], $this->runAction(new Log(), [
            'message' => 'Total: {{ trigger.total | round }}',
        ]));
        $this->assertTrue(new Fail() instanceof EndsRunInterface);
        $this->assertSame(['error' => 'No stock'], $this->runAction(new Fail(), ['message' => 'No stock']));
        $this->assertTrue($this->runAction(new Fail(), [])['error'] !== '');
    }
}

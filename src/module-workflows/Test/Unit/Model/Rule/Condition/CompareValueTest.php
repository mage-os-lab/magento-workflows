<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Rule\Condition;

use Magento\Framework\DataObject;
use Magento\Rule\Model\Condition\Context;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Model\Rule\Condition\CompareValue;
use MageOS\Workflows\Model\Rule\HydrationProviderInterface;
use MageOS\Workflows\Test\Unit\Stub\StubTimezone;
use MageOS\Workflows\Test\Unit\Stub\StubVariableResolver;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use PHPUnit\Framework\TestCase;

class CompareValueTest extends TestCase
{
    /**
     * The run shows what each condition found, also for the items of a loop
     */
    public function testRemembersWhatItFound(): void
    {
        $ctx = new ExecutionContext(new WorkflowExecutionStub(), ['items' => [['sku' => 'A'], ['sku' => 'B']]]);
        $ctx->enterItem(1, ['sku' => 'B']);

        $this->assertSame([true, ['B'], true], $this->check('item.sku', '==', '{{ trigger.items[1].sku }}', $ctx));
        $this->assertSame([false, ['2'], false], $this->check('loop.index', '==', '3', $ctx));
        $this->assertSame([false, [null], false], $this->check('item.name', '==', 'Bag', $ctx));
        $this->assertSame([true, ['2 entries'], true], $this->check('trigger.items', '!empty', '', $ctx));

        $ctx = new ExecutionContext(new WorkflowExecutionStub(), ['items' => [['sku' => 'A']]]);
        $this->assertSame([true, ['1 entry'], true], $this->check('trigger.items', '!empty', '', $ctx));
    }

    /**
     * @return array{bool, array<int, mixed>, bool}
     */
    private function check(string $path, string $operator, string $value, ExecutionContext $ctx): array
    {
        $context = new class extends Context {
            public function __construct()
            {
            }

            public function getLocaleDate()
            {
                return new StubTimezone();
            }
        };
        $condition = new CompareValue(
            $context,
            new StubVariableResolver()
        );
        $condition->setData('attribute', $path)->setData('operator', $operator)->setData('value', $value);
        $result = $condition->validate(new DataObject([HydrationProviderInterface::KEY_CONTEXT => $ctx]));
        $found = array_map(static fn ($v) => $v === null ? null : (string) $v, $condition->getFoundValues());

        return [$result, $found, $condition->isMatched()];
    }
}

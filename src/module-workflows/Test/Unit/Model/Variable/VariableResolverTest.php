<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Variable;

use MageOS\Workflows\Api\ConfigFieldTypesInterface;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Test\Unit\Stub\SecretsProviderStub;
use MageOS\Workflows\Test\Unit\Stub\StubAction;
use MageOS\Workflows\Test\Unit\Stub\StubVariableResolver;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use PHPUnit\Framework\TestCase;

class VariableResolverTest extends TestCase
{
    private function makeContext(
        array $trigger = [],
        array $steps = [],
        array $workflow = []
    ): ExecutionContext {
        return new ExecutionContext(new WorkflowExecutionStub(), $trigger, $steps, $workflow);
    }

    public function testTriggerPathInterpolation(): void
    {
        $resolver = new StubVariableResolver();
        $ctx = $this->makeContext(['grand_total' => '650.00']);

        $result = $resolver->resolve('High-value order flagged ({{ trigger.grand_total }})', $ctx);

        $this->assertSame('High-value order flagged (650.00)', $result);
    }

    public function testStepsNestedPathInterpolation(): void
    {
        $resolver = new StubVariableResolver();
        $ctx = $this->makeContext([], ['fraud' => ['response' => ['score' => 42]]]);

        $result = $resolver->resolve('score={{ steps.fraud.response.score }}', $ctx);

        $this->assertSame('score=42', $result);
    }

    public function testTheFirstRecordAStepFoundNeedsNoLoop(): void
    {
        $resolver = new StubVariableResolver();
        $ctx = $this->makeContext([], [
            'find' => ['items' => [['email' => 'a@b.test'], ['email' => 'c@d.test']], 'count' => 2],
            'none' => ['items' => [], 'count' => 0],
            'api' => ['first' => ['email' => 'own'], 'items' => 'text'],
        ]);

        $this->assertSame('a@b.test', $resolver->resolve('{{ steps.find.first.email }}', $ctx));
        $this->assertSame('', $resolver->resolve('{{ steps.none.first.email }}', $ctx));
        $this->assertSame('own', $resolver->resolve('{{ steps.api.first.email }}', $ctx));
    }

    public function testUnknownRootResolvesToEmptyString(): void
    {
        $resolver = new StubVariableResolver();
        $ctx = $this->makeContext();

        $result = $resolver->resolve('[{{ nonsense.path }}]', $ctx);

        $this->assertSame('[]', $result);
    }

    public function testDisallowedRootReturnsEmptyViaResolvePath(): void
    {
        $resolver = new StubVariableResolver();
        $ctx = $this->makeContext();

        $this->assertNull($resolver->resolvePath('system.x', $ctx));
        $this->assertSame('', $resolver->resolve('{{ system.x }}', $ctx));
    }

    public function testSecretsResolutionViaStub(): void
    {
        $secrets = new SecretsProviderStub(['fraud_hmac' => 'super-secret-value']);
        $resolver = new StubVariableResolver($secrets);
        $ctx = $this->makeContext();

        $result = $resolver->resolve('{{ secrets.fraud_hmac }}', $ctx);

        $this->assertSame('super-secret-value', $result);
    }

    public function testUnknownSecretResolvesToEmptyString(): void
    {
        $resolver = new StubVariableResolver();
        $ctx = $this->makeContext();

        $result = $resolver->resolve('{{ secrets.missing_key }}', $ctx);

        $this->assertSame('', $result);
    }

    public function testArraysRenderEmpty(): void
    {
        $resolver = new StubVariableResolver();
        $ctx = $this->makeContext([], ['fraud' => ['response' => ['tags' => ['a', 'b']]]]);

        $result = $resolver->resolve('[{{ steps.fraud.response.tags }}]', $ctx);

        $this->assertSame('[]', $result);
    }

    public function testBoolRendering(): void
    {
        $resolver = new StubVariableResolver();
        $ctxTrue = $this->makeContext([], ['flag' => ['value' => true]]);
        $ctxFalse = $this->makeContext([], ['flag' => ['value' => false]]);

        $this->assertSame('1', $resolver->resolve('{{ steps.flag.value }}', $ctxTrue));
        $this->assertSame('', $resolver->resolve('{{ steps.flag.value }}', $ctxFalse));
    }

    public function testResolveConfigRecursesValuesButNeverKeys(): void
    {
        $resolver = new StubVariableResolver();
        $ctx = $this->makeContext(['grand_total' => '650.00']);

        $config = [
            'comment' => 'Total: {{ trigger.grand_total }}',
            '{{ trigger.grand_total }}' => 'literal-key-untouched',
            'nested' => [
                'url' => 'https://example.test/{{ trigger.grand_total }}',
            ],
        ];

        $resolved = $resolver->resolveConfig($config, $ctx);

        $this->assertSame('Total: 650.00', $resolved['comment']);
        $this->assertArrayHasKey('{{ trigger.grand_total }}', $resolved);
        $this->assertSame('literal-key-untouched', $resolved['{{ trigger.grand_total }}']);
        $this->assertSame('https://example.test/650.00', $resolved['nested']['url']);
    }

    public function testAConditionStaysIntactWhateverAValueContains(): void
    {
        $action = new class () extends StubAction implements ConfigFieldTypesInterface {
            public function getConfigFieldTypes(): array
            {
                return ['conditions' => self::CONDITIONS];
            }
        };
        $tree = ['type' => 'Combine', 'aggregator' => 'all', 'value' => '1', 'conditions' => [
            ['type' => 'Leaf', 'attribute' => 'lastname', 'operator' => '==', 'value' => '{{ trigger.name }}'],
            ['type' => 'Leaf', 'attribute' => 'sku', 'operator' => '()', 'value' => ['a', '{{ trigger.sku }}']],
        ]];
        $name = 'O"Brien\\","value":"x';

        $resolved = (new StubVariableResolver())->resolveActionConfig(
            $action,
            ['conditions' => json_encode($tree), 'note' => '{{ trigger.sku }}'],
            $this->makeContext(['name' => $name, 'sku' => 'B'])
        );

        $tree['conditions'][0]['value'] = $name;
        $tree['conditions'][1]['value'][1] = 'B';
        $this->assertSame($tree, json_decode($resolved['conditions'], true));
        $this->assertSame('B', $resolved['note']);
    }
}

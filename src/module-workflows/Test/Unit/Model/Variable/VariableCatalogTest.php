<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Variable;

use Magento\Framework\DataObject;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Model\Trigger\TriggerPayload;
use MageOS\Workflows\Model\Variable\VariableCatalog;
use MageOS\Workflows\Model\Variable\VariableResolver;
use MageOS\Workflows\Test\Unit\Stub\SecretsProviderStub;
use MageOS\Workflows\Test\Unit\Stub\StubHydrationProvider;
use MageOS\Workflows\Test\Unit\Stub\StubTriggerRegistry;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use PHPUnit\Framework\TestCase;

class VariableCatalogTest extends TestCase
{
    private const EVENT = 'sales.invoice.created';

    private VariableCatalog $catalog;

    public function setUp(): void
    {
        $registry = new StubTriggerRegistry(
            [self::EVENT => [
                'label' => 'Invoice Created',
                'document' => 'invoice',
                'id_field' => 'order_id',
                'fields' => [['name' => 'invoice.increment_id', 'label' => 'Invoice number', 'sample' => '45']],
            ]],
            ['sales_order' => ['type' => 'sales_order', 'label' => 'Order', 'fields' => [
                ['name' => 'grand_total', 'label' => 'Order total', 'sample' => '129.00'],
                ['name' => 'items', 'label' => 'Order items', 'sample' => null],
            ]]]
        );
        $this->catalog = new VariableCatalog($registry, new TriggerPayload($registry, new StubHydrationProvider([
            'sales_order:9' => new DataObject([
                'entity_id' => 9,
                'grand_total' => '39.0000',
                'weight' => '1.5',
                'items' => [['sku' => 'A', 'qty_ordered' => 2, 'options' => []]],
                'payment' => ['method' => 'checkmo', 'cc_number_enc' => 'secret'],
                'not a path' => 'x',
            ]),
        ])));
    }

    public function testNamesKnownFieldsAndListsTheRestByCode(): void
    {
        $variables = [];
        foreach ($this->catalog->getVariables('event', self::EVENT, 'sales_order', 9) as $variable) {
            $variables[$variable['path']] = $variable;
        }

        $this->assertSame(
            ['Invoice number', 'Invoice Created', true, '45'],
            $this->pick($variables['trigger.invoice.increment_id'])
        );
        $this->assertSame(['Order total', 'Order', true, '39.0000'], $this->pick($variables['trigger.grand_total']));
        $this->assertSame(['Weight', 'Order', false, '1.5'], $this->pick($variables['trigger.weight']));
        $this->assertSame('list', $variables['trigger.items']['type']);
        $this->assertSame(['sku', 'qty_ordered'], $variables['trigger.items']['columns']);
        $this->assertArrayHasKey('trigger.payment.method', $variables);
        $this->assertFalse(isset($variables['trigger.payment.cc_number_enc']));
        $this->assertFalse(isset($variables['trigger.not a path']));
    }

    public function testEveryOfferedTextResolvesToItsSample(): void
    {
        $resolver = new VariableResolver(new SecretsProviderStub());
        $ctx = new ExecutionContext(
            new WorkflowExecutionStub('uuid', 9, 1),
            $this->catalog->getSamplePayload('event', self::EVENT, 'sales_order', 9),
            [],
            ['id' => 1, 'name' => 'Test']
        );
        foreach ($this->catalog->getVariables('event', self::EVENT, 'sales_order', 9) as $variable) {
            if (str_starts_with($variable['path'], 'trigger.') && $variable['type'] === 'text') {
                $this->assertSame(
                    (string) $variable['sample'],
                    $resolver->resolve('{{ ' . $variable['path'] . ' }}', $ctx),
                    $variable['path']
                );
            }
        }
    }

    public function testUsesExampleValuesWithoutAnEntity(): void
    {
        $this->assertSame(
            ['invoice' => ['increment_id' => '45'], 'grand_total' => '129.00', 'items' => null],
            $this->catalog->getSamplePayload('event', self::EVENT, 'sales_order', 0)
        );
    }

    /**
     * @param array<string, mixed> $variable
     * @return array<int, mixed>
     */
    private function pick(array $variable): array
    {
        return [$variable['label'], $variable['group'], $variable['common'], $variable['sample']];
    }
}

<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Trigger;

use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Trigger\Config\Converter;
use MageOS\Workflows\Model\Trigger\TriggerSettings;
use MageOS\Workflows\Model\Validation\Check\TriggerConfigCheck;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationSubject;
use MageOS\Workflows\Test\Unit\PackageLocator;
use MageOS\Workflows\Test\Unit\Stub\StubScopeConfig;
use MageOS\Workflows\Test\Unit\Stub\StubTriggerRegistry;
use PHPUnit\Framework\TestCase;

class TriggerSettingsTest extends TestCase
{
    private const CART = 'quote.abandoned';
    private const INVOICE = 'sales.invoice.unpaid';
    private const HOURS = 'mageos_workflows/scheduler/abandoned_hours';
    private const DAYS = 'mageos_workflows/scheduler/invoice_unpaid_days';

    public function testTheWorkflowDecidesAndTheShopIsTheDefault(): void
    {
        $settings = $this->settings([self::HOURS => '6', self::DAYS => '0']);

        $this->assertSame(3, $settings->getValue(self::CART, ['hours' => '3']));
        $this->assertSame(6, $settings->getValue(self::CART, []));
        $this->assertSame(6, $settings->getValue(self::CART, ['hours' => '']));
        $this->assertSame(0, $settings->getValue(self::INVOICE, []), 'The shop has switched it off');
        $this->assertSame(30, $settings->getValue(self::INVOICE, ['days' => 30]));
        $this->assertSame(4, $this->settings([self::HOURS => ''])->getValue(self::CART, []));
    }

    public function testAnEventIsForTheWorkflowsWithItsNumber(): void
    {
        $settings = $this->settings([self::HOURS => '4']);

        $this->assertTrue($settings->isMeantFor(self::CART, ['hours' => 3], ['hours' => '3']));
        $this->assertFalse($settings->isMeantFor(self::CART, ['hours' => 3], ['hours' => 24]));
        $this->assertFalse($settings->isMeantFor(self::CART, ['hours' => 3]));
        $this->assertTrue($settings->isMeantFor(self::CART, ['hours' => 4]));
        $this->assertTrue($settings->isMeantFor(self::CART, []), 'An event from before the update');
        $this->assertTrue($settings->isMeantFor('sales.order.created', ['hours' => 3]));
    }

    public function testTheEditorGetsAFieldAndASentenceForTheCard(): void
    {
        $form = $this->settings([self::HOURS => '4'])->getForm(self::CART);

        $this->assertSame([[
            'name' => 'hours',
            'label' => 'Hours since the last change of the cart',
            'type' => 'integer',
            'min' => 1,
            'max' => 720,
            'placeholder' => '4',
            'help' => 'Without a number, the setting of the shop counts: 4.',
        ]], $form['fields']);
        $this->assertSame('Cart left for {hours} hours', $form['summary']);
        $this->assertSame('Cart left for 1 hour', $form['summaryOne']);
        $off = $this->settings([self::DAYS => '0'])->getForm(self::INVOICE)['fields'][0];
        $this->assertFalse(isset($off['placeholder']));
        $this->assertStringContainsString('never starts', $off['help']);
        $this->assertNull($this->settings([])->getForm('sales.order.created'));
    }

    public function testWrongNumbersAreRefused(): void
    {
        $this->assertSame([], $this->check(self::CART, ['hours' => '3']));
        $this->assertSame([], $this->check(self::CART, []));
        foreach (['0', '-1', '2.5', 'three', '721', ['3']] as $hours) {
            $this->assertSame(
                ['"Hours since the last change of the cart" needs a whole number from 1 to 720.'],
                $this->check(self::CART, ['hours' => $hours])
            );
        }
        $this->assertCount(1, $this->check(self::INVOICE, []));
        $this->assertSame([], $this->check(self::INVOICE, ['days' => 30]));
        $this->assertSame([], $this->check('sales.order.created', ['hours' => 'x']));
    }

    public function testTheDefinitionKeepsTheNumbers(): void
    {
        $definition = ['schema' => 5, 'steps' => [], 'entry' => null, 'trigger_config' => ['hours' => '3']];

        $this->assertSame($definition, Definition::fromArray($definition)->toArray());
        $this->assertSame(['hours' => '3'], Definition::fromArray($definition)->getTriggerConfig());
        $empty = Definition::fromArray(['trigger_config' => []] + $definition)->toArray();
        $this->assertFalse(isset($empty['trigger_config']));
        $this->expectException(\InvalidArgumentException::class);
        Definition::fromArray(['trigger_config' => 'x'] + $definition);
    }

    /**
     * @param array<string, mixed> $config
     * @return string[]
     */
    private function check(string $event, array $config): array
    {
        $check = new TriggerConfigCheck($this->settings([self::HOURS => '4', self::DAYS => '0']));

        return array_map(static fn ($message): string => $message->getMessage(), $check->check(
            new ValidationSubject(
                (string) json_encode(['schema' => 5, 'steps' => [], 'trigger_config' => $config]),
                null,
                'event',
                $event,
                null,
                null,
                true
            ),
            new ValidationContext(ValidationContext::MODE_SYSTEM)
        ));
    }

    /**
     * @param array<string, string> $config of the shop
     */
    private function settings(array $config): TriggerSettings
    {
        $triggers = [];
        foreach (PackageLocator::packageRoots() as $root) {
            if (is_file($root . '/etc/workflow_triggers.xml')) {
                $document = new \DOMDocument();
                $document->load($root . '/etc/workflow_triggers.xml');
                $triggers += (new Converter())->convert($document)['triggers'];
            }
        }
        return new TriggerSettings(new StubTriggerRegistry($triggers), new StubScopeConfig($config));
    }
}

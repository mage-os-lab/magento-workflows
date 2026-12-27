<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Definition;

use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Definition\StepNames;
use PHPUnit\Framework\TestCase;

class DefinitionV5Test extends TestCase
{
    private function fixture(): Definition
    {
        $file = dirname(__DIR__, 6) . '/spec/fixtures/large-order-items-loop.json';
        $envelope = json_decode((string) file_get_contents($file), true);
        return Definition::fromArray($envelope['definition']);
    }

    public function testLoopRoundTripsAndDeclaresItsEdges(): void
    {
        $definition = $this->fixture();
        $this->assertSame(['body' => 'is_large', 'next' => 'summary'], $definition->getStepEdges('each_item'));
        $this->assertSame(
            $definition->toArray(),
            Definition::fromJson($definition->toJson())->toArray()
        );
        $this->assertSame(5, $definition->toArray()['schema']);
    }

    public function testLoopStepsAreEverythingBehindTheBodyEdge(): void
    {
        $definition = $this->fixture();
        $this->assertSame(['is_large', 'mail'], $definition->getLoopSteps('each_item'));
    }

    public function testAnUnfinishedLoopIsStillReadable(): void
    {
        $definition = Definition::fromArray([
            'schema' => 5,
            'entry' => 'loop',
            'steps' => ['loop' => ['type' => 'foreach']],
        ]);
        $this->assertSame(['body' => null, 'next' => null], $definition->getStepEdges('loop'));
        $this->assertSame([], $definition->getLoopSteps('loop'));
    }

    public function testBodyMustPointToAStep(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Definition::fromArray([
            'schema' => 5,
            'entry' => 'loop',
            'steps' => ['loop' => ['type' => 'foreach', 'list' => 'trigger.items', 'body' => 'gone']],
        ]);
    }

    public function testAWaitUntilATimeKeepsItsMeaningFromBefore(): void
    {
        $getConfig = static fn (int $schema, array $config): array => Definition::fromArray([
            'schema' => $schema,
            'entry' => 'w',
            'steps' => ['w' => ['type' => 'delay', 'config' => $config]],
        ])->getStep('w')['config'];
        $days = ['duration' => 'P3D', 'at' => '09:00'];

        $this->assertSame($days + ['full_days' => true], $getConfig(4, $days));
        $this->assertSame($days, $getConfig(5, $days));
        $this->assertSame(['duration' => 'P3D'], $getConfig(4, ['duration' => 'P3D']));
    }

    public function testVersion4IsStillAccepted(): void
    {
        $definition = Definition::fromArray(['schema' => 4, 'entry' => 's', 'steps' => ['s' => ['type' => 'stop']]]);
        $this->assertSame(5, $definition->toArray()['schema']);
    }

    public function testTheStepsBeforeAStepComeInTheOrderTheyRun(): void
    {
        $action = static fn (?string $next): array => ['type' => 'action', 'action' => 'a.b', 'next' => $next];
        $definition = Definition::fromArray(['schema' => 5, 'entry' => 'first', 'steps' => [
            'last' => $action(null),
            'coupon' => $action('last'),
            'check' => ['type' => 'branch', 'conditions_serialized' => '', 'on_true' => 'coupon', 'on_false' => 'last'],
            'first' => $action('check'),
            'elsewhere' => $action(null),
        ]]);

        $this->assertSame(['first', 'check', 'coupon'], $definition->getStepsBefore('last'));
        $this->assertSame([], $definition->getStepsBefore('first'));
    }

    public function testNamesOfPathsAndSettingsOfTheStartArePartOfIt(): void
    {
        $data = [
            'schema' => 5,
            'entry' => 's',
            'steps' => ['s' => ['type' => 'switch', 'default' => null, 'cases' => [
                ['key' => 'p1', 'label' => 'Постоянные клиенты', 'next' => null],
            ]]],
            'trigger_config' => ['hours' => 3],
        ];
        $definition = Definition::fromJson(Definition::fromArray($data)->toJson());

        $this->assertSame(['hours' => 3], $definition->getTriggerConfig());
        $this->assertSame('Постоянные клиенты', StepNames::getPathName($definition->getStep('s'), 'p1'));
        $this->assertFalse(isset(Definition::fromArray(['trigger_config' => []] + $data)->toArray()['trigger_config']));

        foreach ([['trigger_config' => 'x'], ['trigger_config' => [3]]] as $broken) {
            try {
                Definition::fromArray($broken + $data);
                $this->fail('Accepted ' . json_encode($broken));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('trigger_config', $e->getMessage());
            }
        }
        $data['steps']['s']['cases'][0]['label'] = str_repeat('x', 101);
        $this->expectException(\InvalidArgumentException::class);
        Definition::fromArray($data);
    }
}

<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Validation;

use Magento\Eav\Model\Config as EavConfig;
use MageOS\Workflows\Model\DryRun\RecentEntityProviderPool;
use MageOS\Workflows\Model\Rule\Condition\CompareValue;
use MageOS\Workflows\Model\Rule\Condition\TriggerData;
use MageOS\Workflows\Model\Rule\ConditionMetaProvider;
use MageOS\Workflows\Model\Rule\ConditionTypeResolver;
use MageOS\Workflows\Model\Validation\Check\ConditionFieldsCheck;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationSubject;
use MageOS\Workflows\Model\Variable\VariableCatalog;
use MageOS\Workflows\Test\Unit\Stub\StubTriggerRegistry;
use PHPUnit\Framework\TestCase;

class ConditionFieldsCheckTest extends TestCase
{
    private bool $hasRecords = true;

    /**
     * @param array<string, array<string, mixed>> $steps
     * @return array<int, array{0: string, 1: ?string, 2: ?string}> unknown field, step and case
     */
    private function findings(?array $conditions, array $steps = [], string $event = 'sales.order.created'): array
    {
        // Fields that start with "bad" don't exist
        $meta = new class extends ConditionMetaProvider {
            public function __construct()
            {
            }

            public function findMisfits(string $entityType, array $tree): array
            {
                return array_values(array_filter(
                    $tree['conditions'] ?? [],
                    static fn (array $child): bool => str_starts_with($child['attribute'] ?? '', 'bad')
                        || $child['type'] === 'Some\\Group'
                ));
            }
        };
        $catalog = new class extends VariableCatalog {
            public function __construct()
            {
            }

            public function getSamplePayload(
                string $triggerType,
                string $triggerRef,
                string $entityType,
                int $entityId,
                array $known = []
            ): array {
                return $entityId > 0 ? ['weight' => null, 'bad_but_there' => 1, 'payment' => ['method' => 'x']] : ['from_status' => 'new'];
            }
        };
        $recent = new class ($this->hasRecords) extends RecentEntityProviderPool {
            public function __construct(private readonly bool $hasRecords)
            {
            }

            public function getRecent(string $entityType, int $limit = self::DEFAULT_LIMIT): array
            {
                return $this->hasRecords ? [['id' => 7, 'label' => '#7']] : [];
            }
        };
        $check = new ConditionFieldsCheck(
            $meta,
            new ConditionTypeResolver(),
            new StubTriggerRegistry(['sales.order.created' => []]),
            $catalog,
            $recent,
            new class extends EavConfig {
                public function __construct()
                {
                }

                public function getEntityAttributeCodes($entityType, $object = null)
                {
                    return ['image'];
                }
            }
        );
        $messages = $check->check(
            new ValidationSubject(
                (string) json_encode([
                    'schema' => 5,
                    'entry' => array_key_first($steps) ?? 'end',
                    'steps' => $steps ?: ['end' => ['type' => 'stop']],
                ]),
                $conditions === null ? null : $this->tree($conditions),
                'event',
                $event,
                'sales_order'
            ),
            new ValidationContext()
        );
        return array_map(function ($message): array {
            $this->assertSame('warning', $message->getSeverity());
            preg_match('/uses "([^"]*)"/', $message->getMessage(), $field);
            return [$field[1], $message->getStepKey(), $message->getEdge()];
        }, $messages);
    }

    /**
     * @param array<int, array{0: string, 1: string}> $conditions type and attribute
     */
    private function tree(array $conditions): string
    {
        return (string) json_encode(['type' => 'Root', 'conditions' => array_map(
            static fn (array $condition): array => array_combine(['type', 'attribute'], $condition),
            $conditions
        )]);
    }

    public function testNamesEachUnknownFieldOnceAndWhereItIs(): void
    {
        $bad = ['Leaf', 'bad_field'];
        $this->assertSame([['bad_field', null, null]], $this->findings([$bad, $bad, ['Leaf', 'status']]));
        // Not offered, but the record has it
        $this->assertSame([], $this->findings([['Leaf', 'bad_but_there']]));
        $this->assertSame([['Group', null, null]], $this->findings([['Some\\Group', '']]));
        $this->assertSame([], $this->findings(null));
        $this->assertSame(
            [['bad_field', 'check', null], ['bad_field', 'route', 'case:two']],
            $this->findings(null, [
                'check' => [
                    'type' => 'branch',
                    'conditions_serialized' => $this->tree([$bad]),
                    'on_true' => 'route',
                    'on_false' => null,
                ],
                'route' => ['type' => 'switch', 'default' => null, 'cases' => [
                    ['key' => 'one', 'conditions_serialized' => $this->tree([['Leaf', 'status']]), 'next' => null],
                    ['key' => 'two', 'conditions_serialized' => $this->tree([$bad]), 'next' => null],
                ]],
            ])
        );
    }

    public function testValuesFromTheEventAreComparedWithTheTriggerAndARealRecord(): void
    {
        $conditions = [
            [TriggerData::class, 'from_status'],
            [TriggerData::class, 'weight'],
            [TriggerData::class, 'image'], // a product without an image lacks it
            [TriggerData::class, 'payment.unknown_detail'],
            [TriggerData::class, 'wieght'],
            [CompareValue::class, 'trigger.weight'],
            [CompareValue::class, 'trigger.statsu'],
            [CompareValue::class, 'steps.find.count'],
        ];
        $this->assertSame([['wieght', null, null], ['statsu', null, null]], $this->findings($conditions));
        // An event nobody described may carry anything
        $this->assertSame([], $this->findings($conditions, [], 'somebody.elses_event'));

        $this->hasRecords = false;
        $this->assertSame([], $this->findings($conditions));
    }
}

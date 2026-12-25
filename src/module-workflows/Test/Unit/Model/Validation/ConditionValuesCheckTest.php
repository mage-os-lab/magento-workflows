<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Validation;

use MageOS\Workflows\Model\Editor\AdminNumbers;
use MageOS\Workflows\Model\Rule\ConditionMetaProvider;
use MageOS\Workflows\Model\Rule\ConditionTypeResolver;
use MageOS\Workflows\Model\Rule\Operators;
use MageOS\Workflows\Model\Validation\Check\ConditionValuesCheck;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationSubject;
use MageOS\Workflows\Test\Unit\Stub\StubLocaleResolver;
use PHPUnit\Framework\TestCase;

class ConditionValuesCheckTest extends TestCase
{
    /**
     * @param array<string, array<string, mixed>> $steps
     * @return array<int, array{0: string, 1: ?string, 2: ?string}> message, step and case
     */
    private function findings(?array $conditions, array $steps = [], bool $isLive = true): array
    {
        $meta = new class extends ConditionMetaProvider {
            public function __construct()
            {
            }

            public function describe(string $entityType, array $node): ?array
            {
                return [
                    'label' => $node['attribute'] . ' ' . Operators::getLabels()[$node['operator']],
                    'input_type' => ['total' => 'numeric', 'created_at' => 'date'][$node['attribute']] ?? 'string',
                    'choices' => $node['attribute'] === 'country' ? ['DE', 'AT', '1'] : [],
                ];
            }
        };
        $messages = (new ConditionValuesCheck(
            $meta,
            new ConditionTypeResolver(),
            new AdminNumbers(new StubLocaleResolver('de_DE'))
        ))->check(
            new ValidationSubject(
                (string) json_encode(['schema' => 5, 'entry' => null, 'steps' => (object) $steps]),
                $conditions === null ? null : (string) json_encode($conditions),
                'event',
                'sales.order.created',
                'sales_order',
                null,
                $isLive
            ),
            new ValidationContext(ValidationContext::MODE_ADMIN_CONTEXT)
        );
        return array_map(function ($message): array {
            $this->assertSame(
                $message->getCode() === 'CONDITION_VALUE_UNKNOWN' ? 'warning' : 'error',
                $message->getSeverity()
            );
            return [$message->getMessage(), $message->getStepKey(), $message->getEdge()];
        }, $messages);
    }

    private static function leaf(string $attribute, string $operator, mixed $value): array
    {
        return ['type' => 'Leaf', 'attribute' => $attribute, 'operator' => $operator, 'value' => $value];
    }

    public function testAConditionWithoutAValueCannotGoLive(): void
    {
        $tree = ['type' => 'Group', 'conditions' => [
            ['type' => 'Group', 'conditions' => [self::leaf('email', '{}', ' ')]],
            self::leaf('coupon', 'empty', ''),
            self::leaf('group', '==', '0'),
        ]];
        $message = 'The condition "email contains" has no value. Fill it in.'
            . ' If you mean records without a value, choose "is empty".';

        $this->assertSame([[$message, null, null]], $this->findings($tree));
        $this->assertSame([], $this->findings($tree, [], false), 'A draft can be unfinished');
        $serialized = (string) json_encode($tree);
        $this->assertSame([[$message, 'b', null], [$message, 's', 'case:vip']], $this->findings(null, [
            'b' => ['type' => 'branch', 'conditions_serialized' => $serialized],
            's' => ['type' => 'switch', 'cases' => [
                ['key' => 'vip', 'conditions_serialized' => $serialized, 'next' => null],
            ]],
        ]));
    }

    public function testAValueThatIsNotInTheList(): void
    {
        foreach ([['==', 'DE'], ['()', 'DE, AT'], ['()', ['DE', 1]], ['==', '{{ trigger.x }}'], ['empty', 'x']] as $good) {
            $this->assertSame([], $this->findings(self::leaf('country', ...$good)));
        }
        $text = 'The condition "country %s" uses "%s", which this shop doesn\'t have in its list. Choose the value again.';
        foreach ([
            ['==', 'Germany', 'is', 'Germany'],
            ['!=', '7', 'is not', '7'],
            ['()', 'DE,XX', 'is one of', 'XX'],
            ['()', ['XX', 'DE'], 'is one of', 'XX'],
        ] as [$operator, $value, $label, $unknown]) {
            $this->assertSame(
                [[sprintf($text, $label, $unknown), null, null]],
                $this->findings(self::leaf('country', $operator, $value))
            );
        }
    }

    public function testNumbersAndDates(): void
    {
        foreach ([['>', '500'], ['>', '49.90'], ['()', '5, 10'], ['>', '{{ trigger.subtotal }}'], ['empty', 'x']] as $good) {
            $this->assertSame([], $this->findings(self::leaf('total', ...$good)));
        }
        foreach (['2026-12-24', '-30 days', '2026-12-24 10:00:00'] as $good) {
            $this->assertSame([], $this->findings(self::leaf('created_at', '<=', $good)));
        }
        $this->assertSame(
            'The condition "total is more than" needs a number like 1000 or 49,90, not "500 EUR".',
            $this->findings(self::leaf('total', '>', '500 EUR'))[0][0]
        );
        $this->assertSame([], $this->findings(self::leaf('trigger.x', '==', 'abc')));
        $this->assertSame([], $this->findings(self::leaf('trigger.x', '>', '-3 days')));
        $this->assertSame(
            'The condition "trigger.x is more than" needs a number like 1000 or 49,90, not "1.000,50".',
            $this->findings(self::leaf('trigger.x', '>', '1.000,50'))[0][0]
        );
        $this->assertSame(
            'The condition "created_at is at most" needs a date like 2026-12-24 or "-30 days", not "last week".',
            $this->findings(self::leaf('created_at', '<=', 'last week'))[0][0]
        );
    }

    public function testSaysWhatIsMissing(): void
    {
        $this->assertSame(
            [
                ['Choose which related record to check.', null, null],
                ['A condition doesn\'t say what to check. Choose a field, or remove it.', null, null],
            ],
            $this->findings(['type' => 'Group', 'conditions' => [
                ['type' => 'Related', 'relation' => '', 'conditions' => []],
                self::leaf('', '==', ''),
            ]])
        );
    }
}

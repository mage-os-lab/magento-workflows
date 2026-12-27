<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Validation;

use MageOS\Workflows\Api\ActionInterface;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\ConfigFieldTypesInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Model\Math\Decimal;
use MageOS\Workflows\Model\Math\Expression;
use MageOS\Workflows\Model\Rule\Condition\CompareValue;
use MageOS\Workflows\Model\Text\Filters;
use MageOS\Workflows\Model\Text\Parser;
use MageOS\Workflows\Model\Validation\Check\TextCheck;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationSubject;
use MageOS\Workflows\Test\Unit\Stub\StubAction;
use PHPUnit\Framework\TestCase;

class TextCheckTest extends TestCase
{
    /**
     * @return string[]
     */
    private function codes(array $config, array $step = [], ?string $conditions = null): array
    {
        $definition = ['schema' => 5, 'entry' => 'a', 'steps' => [
            'a' => $step + ['type' => 'action', 'action' => 'notify.email', 'config' => $config],
        ]];
        $typed = new class implements ActionInterface, ConfigFieldTypesInterface {
            public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
            {
                return ActionResult::success();
            }

            public function getConfigFieldTypes(): array
            {
                return ['search' => self::CONDITIONS, 'expression' => self::EXPRESSION, 'url' => self::ADDRESS];
            }
        };
        $withForm = new class ('with.form') extends StubAction {
            public function getConfigForm(): array
            {
                return [
                    ['name' => 'message', 'label' => 'Text', 'type' => 'textarea'],
                    ['name' => 'headers', 'label' => 'Headers', 'type' => 'textarea', 'secrets' => true],
                    ['name' => 'key', 'label' => 'Key', 'type' => 'secret'],
                ];
            }
        };
        $check = new TextCheck(
            new Parser(),
            new Filters(),
            new ActionPool(['typed' => $typed, 'with.form' => $withForm]),
            new Expression(new Decimal())
        );
        return array_map(
            static fn ($message): string => $message->getCode() . ':' . $message->getStepKey()
                . ($message->getField() === null ? '' : '.' . $message->getField()),
            $check->check(
                new ValidationSubject((string) json_encode($definition), $conditions),
                new ValidationContext()
            )
        );
    }

    private function compare(string $value): string
    {
        return (string) json_encode(['conditions' => [
            ['type' => CompareValue::class, 'attribute' => 'trigger.x', 'operator' => '==', 'value' => $value],
            ['type' => 'Other', 'attribute' => 'x', 'operator' => '==', 'value' => '{% if %}'],
        ]]);
    }

    public function testFindings(): void
    {
        $this->assertSame([], $this->codes(['body' => '{{ trigger.x | upcase }} 50% {{var x.y}} {%', 'n' => 3]));
        $this->assertSame(['TEXT_INVALID:a.headers'], $this->codes(['headers' => [['value' => '{% if trigger.x %}']]]));
        $this->assertSame(
            ['TEXT_FILTER_UNKNOWN:a.body'],
            $this->codes(['body' => '{% for i in trigger.items %}{% if i %}{{ i.sku | shout }}{% endif %}{% endfor %}'])
        );
    }

    /**
     * Otherwise the customer reads {% unless forloop.last %} in an email
     */
    public function testPlaceholdersAndTagsThatStayInTheText(): void
    {
        foreach ([
            '{{ trigger.total | round(2) }}', '{{ trigger.name | replace: "a" "b" }}', '{% unless trigger.x %}',
            '{% for i in trigger.items %}{{ i.sku | upcase() }}{% endfor %}',
        ] as $text) {
            $this->assertSame(['TEXT_NOT_READABLE:a.body'], $this->codes(['body' => $text]), $text);
        }
    }

    public function testValuesOfConditions(): void
    {
        $broken = $this->compare('{% if trigger.x %}');
        $this->assertSame(['TEXT_INVALID:'], $this->codes([], [], $broken));
        $this->assertSame(
            ['TEXT_INVALID:a'],
            $this->codes([], ['type' => 'branch', 'conditions_serialized' => $broken, 'on_true' => null])
        );
        $this->assertSame(
            ['TEXT_INVALID:a'],
            $this->codes([], ['type' => 'switch', 'cases' => [['key' => 'k'], [
                'key' => 'l', 'conditions_serialized' => $broken,
            ]]])
        );
        $this->assertSame([], $this->codes([], [], $this->compare('{{ trigger.y | default: "a" }}')));
        // In a search every value may have placeholders
        $this->assertSame(
            ['TEXT_NOT_READABLE:a.search', 'TEXT_INVALID:a.search'],
            $this->codes(['search' => $this->compare('{{ trigger.y | x() }}')], ['action' => 'typed'])
        );
    }

    public function testStoredKeysOnlyGoWhereTheyBelong(): void
    {
        $form = ['action' => 'with.form'];
        $refused = ['TEXT_SECRET_NOT_ALLOWED:a'];
        $this->assertSame(['TEXT_SECRET_NOT_ALLOWED:a.message'], $this->codes(['message' => 'Key: {{ secrets.api_key }}'], $form));
        $this->assertSame(['TEXT_SECRET_NOT_ALLOWED:a.message'], $this->codes(['message' => '{% if secrets.x %}a{% endif %}'], $form));
        $this->assertSame(['TEXT_SECRET_NOT_ALLOWED:a.message'], $this->codes(['message' => [['value' => '{{ secrets.x }}']]], $form));
        $this->assertSame(['TEXT_SECRET_NOT_ALLOWED:a.unknown'], $this->codes(['unknown' => '{{ secrets.x }}'], $form));
        $this->assertSame([], $this->codes(['headers' => 'X: {{ secrets.x }}', 'key' => '{{ secrets.x }}'], $form));
        $this->assertSame([], $this->codes(['message' => 'We keep secrets. {{ trigger.secrets }}'], $form));
        // Nobody knows what an action without a form does with it
        $this->assertSame([], $this->codes(['message' => '{{ secrets.x }}'], ['action' => 'typed']));

        $compare = $this->compare('{{ secrets.x }}');
        $this->assertSame($refused, $this->codes([], ['type' => 'branch', 'conditions_serialized' => $compare]));
        $this->assertSame($refused, $this->codes([], ['type' => 'switch', 'cases' => [
            ['key' => 'k', 'conditions_serialized' => $compare],
        ]]));
        $this->assertSame(['TEXT_SECRET_NOT_ALLOWED:'], $this->codes([], [], $compare));
    }

    public function testOnlyAReferenceToAStoredKeyCanSignARequest(): void
    {
        $form = ['action' => 'with.form'];
        $signed = '{{ trigger.sku | hmac_sha256: secrets.delivery }}';
        $this->assertSame([], $this->codes(['headers' => $signed], $form));
        $this->assertSame(['TEXT_SECRET_NOT_ALLOWED:a.message'], $this->codes(['message' => $signed], $form));
        foreach (['hmac_sha256: "literal"', 'hmac_sha256', 'hmac_sha1: trigger.name', 'hmac_bad: secrets.key'] as $bad) {
            $this->assertSame(['TEXT_INVALID:a.headers'], $this->codes(['headers' => '{{ trigger.id | ' . $bad . ' }}'], $form));
        }
    }

    public function testAStepWithAStoredKeyNamesItsServer(): void
    {
        $call = ['type' => 'action', 'action' => 'typed'];
        $url = 'https://{{ trigger.x }}/orders';

        $this->assertSame([], $this->codes(['url' => $url], $call));
        $this->assertSame(
            ['TEXT_SERVER_OPEN:a'],
            $this->codes(['url' => $url, 'headers' => 'X-Key: {{ secrets.erp }}'], $call)
        );
    }

    public function testCalculations(): void
    {
        foreach ([
            '{{ trigger.total }} * 10%' => [],
            'if("{{ trigger.status }}" = "x", 1, 2)' => [],
            '{% if trigger.x %}1 +{% else %}2 +{% endif %} 3' => [],
            '' => [],
            '{{ trigger.total }} *' => ['CALCULATION_INVALID:a.expression'],
            '{{ trigger.total }} {{ trigger.tax }}' => ['CALCULATION_INVALID:a.expression'],
            'system(1)' => ['CALCULATION_INVALID:a.expression'],
            '{% if trigger.x %}1' => ['TEXT_INVALID:a.expression'],
        ] as $expression => $codes) {
            $this->assertSame(
                $codes,
                $this->codes(['expression' => $expression], ['action' => 'typed']),
                $expression
            );
        }
    }
}

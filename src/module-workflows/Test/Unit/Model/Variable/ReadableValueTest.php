<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Variable;

use MageOS\Workflows\Api\ActionInterface;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\ConfigFieldTypesInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Model\Action\FindRecords;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Model\Search\RecordSearch;
use MageOS\Workflows\Model\Text\ShopFormat;
use MageOS\Workflows\Model\Variable\ReadableValue;
use MageOS\Workflows\Test\Unit\Stub\SecretsProviderStub;
use MageOS\Workflows\Test\Unit\Stub\StubRecordSource;
use MageOS\Workflows\Test\Unit\Stub\StubVariableResolver;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use PHPUnit\Framework\TestCase;

class ReadableValueTest extends TestCase
{
    private const ORDER = [
        'increment_id' => '000000018',
        'grand_total' => '708.0000',
        'base_grand_total' => '650.0000',
        'order_currency_code' => 'EUR',
        'base_currency_code' => 'USD',
        'status' => 'new',
        'guest' => '0',
        'created_at' => '2026-12-24 10:30:00',
        'total_qty_ordered' => '3.0000',
        'weight' => '1.5000',
        'shipping_country' => 'DE',
        'sku' => '10.5000',
        'items' => [
            ['name' => 'Bag', 'sku' => 'B-1', 'qty_ordered' => '2.0000', 'price' => '34.0000'],
            ['name' => 'Cap', 'sku' => '', 'qty_ordered' => '1.0000', 'price' => '0.0000'],
        ],
    ];

    public function testPeopleReadValuesAsTheyKnowThem(): void
    {
        $texts = [
            'price in the currency of the order' => ['{{ trigger.grand_total }}', '€708.00'],
            'price in the currency of the shop' => ['{{ trigger.base_grand_total }}', '$650.00'],
            'name of a choice' => ['{{ trigger.status }}', 'New'],
            'yes or no' => ['{{ trigger.guest }}', 'No'],
            'time' => ['{{ trigger.created_at | upcase }}', 'DEC 24, 2026, 10:30 AM'],
            'quantity' => ['{{ trigger.total_qty_ordered }} and {{ trigger.weight }}', '3 and 1.5'],
            'country' => ['{{ trigger.shipping_country }}', 'Germany'],
            'a SKU is no number' => ['{{ trigger.sku }}', '10.5000'],
            'the usual line' => ['{{ trigger.items | lines }}', "2 × Bag (B-1)\n1 × Cap"],
            'a line of your own' => ['{{ trigger.items | lines: "[name]: [price]" }}', "Bag: €34.00\nCap: €0.00"],
            'columns below each other' => [
                '{{ trigger.items | table: "name: Product, qty: Number, price" }}',
                "Product | Number |  Price\nBag     |      2 | €34.00\nCap     |      1 |  €0.00",
            ],
            'entries of a loop' => [
                '{% for product in trigger.items %}{{ product.qty_ordered }}x{{ product.price }} {% endfor %}',
                '2x€34.00 1x€0.00 ',
            ],
            'an example of nothing' => ['{{ trigger.missing | default: "none" }}', 'none'],
        ];
        foreach ($texts as $name => [$text, $expected]) {
            $this->assertSame($expected, $this->fill($text, 'message'), $name);
        }
    }

    public function testAnEmptyValueLeavesNoGap(): void
    {
        $this->assertSame('Hello,', $this->fill('Hello {{ trigger.first }},', 'message'));
        $this->assertSame("Hello,\nthanks", $this->fill("Hello {{ trigger.first }} {{ trigger.last }},\nthanks", 'message'));
        $this->assertSame('Dear Bag!', $this->fill('Dear {{ trigger.first }} {{ trigger.items.first.name }}!', 'message'));
        $this->assertSame(
            'Customer: B-1',
            $this->fill('Customer: {{ trigger.first }} {{ trigger.last }}, {{ trigger.items.first.sku }}', 'message')
        );
        $this->assertSame('Number 7.', $this->fill('Number 7 ({{ trigger.carrier }}).', 'message'));
        $this->assertSame('Berlin', $this->fill('{{ trigger.postcode }} Berlin{{ trigger.country }}', 'message'));
        $this->assertSame('<p>Hello,</p>', $this->fill('<p>Hello {{ trigger.first }},</p>', 'html'));
        $this->assertSame('Hello,<br />' . "\nBye", $this->fill("Hello {{ trigger.first }},\nBye", 'email_text'));
        $this->assertSame('Thank you!', $this->fill('Thank you, {{ trigger.first }}!', 'message'));
        $this->assertSame('Main St, Berlin', $this->fill('Main St, {{ trigger.region }}, Berlin', 'message'));
        $this->assertSame("Main St\nBerlin", $this->fill("Main St\n{{ trigger.region }}\nBerlin", 'message'));
        $this->assertSame("One\n\nTwo", $this->fill("One\n\n{{ trigger.region }}\n\nTwo", 'message'));
        $this->assertSame('a , b', $this->fill('a {{ trigger.first }}, b', 'other'), 'Only for people');
    }

    public function testADescriptionReadsLikeText(): void
    {
        $value = '<style>.a{color:red}</style><p>Light &amp; <b>solid</b></p><ul><li>One</li><li>Two</li></ul>';
        $shown = (new ReadableValue(new ActionPool()))->toText($value, 'description', new ShopFormat());
        $this->assertSame("Light & solid\n- One\n- Two", $shown);
        $this->assertSame('3 < 5 and 7 > 6', (new ReadableValue(new ActionPool()))->toText('3 < 5 and 7 > 6', 'title', new ShopFormat()));
    }

    public function testProgramsGetValuesAsTheyAre(): void
    {
        $texts = [
            'JSON' => ['{"total": {{ trigger.grand_total }}}', 'json', '{"total": 708.0000}'],
            'a setting' => ['{{ trigger.grand_total }}', 'other', '708.0000'],
            'a format of its own' => ['{{ trigger.grand_total | round: 1 }}', 'message', '708'],
            'a comparison' => ['{% if trigger.grand_total == 708 %}same{% endif %}', 'message', 'same'],
            'an address' => [
                'https://a.test/{{ trigger.shipping_country }}/{{ trigger.guest }} {{ trigger.guest }}',
                'message',
                'https://a.test/DE/0 No',
            ],
        ];
        foreach ($texts as $name => [$text, $type, $expected]) {
            $this->assertSame($expected, $this->fill($text, $type), $name);
        }
    }

    public function testTheKindOfAValue(): void
    {
        $values = $this->readableValue();
        $kinds = [
            ['total', '1.0', [], ReadableValue::MONEY],
            ['comparison_after_refunds', '1.0', ['currency' => 'EUR'], ReadableValue::MONEY],
            ['after_refunds_change', '-5.00', [], ReadableValue::MONEY],
            ['revenue_change', '10.00', [], ReadableValue::MONEY],
            ['revenue_change_percent', '20.00', [], ReadableValue::NUMBER],
            ['row_total_incl_tax', '', [], ReadableValue::MONEY],
            ['to_price', '34', [], ReadableValue::MONEY],
            ['total_qty', '2.0000', [], ReadableValue::NUMBER],
            ['tax_percent', '19.0000', [], ReadableValue::NUMBER],
            ['discount_amount', '10', ['simple_action' => 'by_percent'], ReadableValue::NUMBER],
            ['balance', '100', ['points' => 20], ReadableValue::NUMBER],
            ['from_status', 'new', [], ReadableValue::CHOICE],
            ['birthday', '1990-05-04 00:00:00', [], ReadableValue::DATE],
            ['updated_at', '', [], ReadableValue::TIME],
            ['scheduled_at', '2026-01-15T09:00:00Z', [], ReadableValue::TIME],
            ['comment', '2026-99-99', [], ReadableValue::TEXT],
            ['is_virtual', '1', [], ReadableValue::YES_NO],
            ['anything', true, [], ReadableValue::YES_NO],
            ['country_id', 'DE', [], ReadableValue::COUNTRY],
            ['increment_id', '000000018', [], ReadableValue::TEXT],
        ];
        foreach ($kinds as [$field, $value, $record, $expected]) {
            $this->assertSame($expected, $values->getKind($value, $field, 'sales_order', $record), $field);
        }
        // What an approval asks for: 12 can be boxes
        $this->assertSame('12', $this->fill('{{ steps.ask.payload.amount }}', 'message', [
            'ask' => ['payload' => ['amount' => 12]],
        ]));
    }

    public function testWhatAConditionCanCompareWith(): void
    {
        $values = $this->readableValue();
        $labels = static fn (string $kind, string $field): array => array_column(
            $values->getOptions($kind, $field, 'sales_order'),
            'label',
            'value'
        );

        $this->assertSame(['new' => 'New'], $labels(ReadableValue::CHOICE, 'to_status'));
        $this->assertSame([1 => 'Yes', 0 => 'No'], $labels(ReadableValue::YES_NO, 'is_customer_notified'));
        $this->assertSame([], $labels(ReadableValue::TEXT, 'email'));
    }

    public function testAnotherLanguage(): void
    {
        $german = new ShopFormat(new \DateTimeZone('Europe/Berlin'), 'de_DE', 'EUR');
        $values = $this->readableValue();

        $this->assertSame('Frankreich', $values->toText('FR', 'country_id', $german));
        $this->assertSame("1.250,50\u{a0}€", $values->toText('1250.5', 'price', $german));
        $this->assertSame('1,5', $values->toText('1.5000', 'weight', $german));
        $this->assertSame('24.12.2026', $values->toText('2026-12-24', 'from_date', $german));
    }

    public function testAChoiceNobodyKnowsStaysAsItIs(): void
    {
        $this->assertSame('old_status', $this->readableValue()->toText('old_status', 'status', new ShopFormat(), 'sales_order'));
    }

    /**
     * @param array<string, array<string, mixed>> $steps
     */
    private function fill(string $text, string $type, array $steps = []): string
    {
        $action = new class($type) implements ActionInterface, ConfigFieldTypesInterface {
            public function __construct(private readonly string $type)
            {
            }

            public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
            {
                return ActionResult::success();
            }

            public function getConfigFieldTypes(): array
            {
                return ['text' => $this->type];
            }
        };
        $resolver = new StubVariableResolver(new SecretsProviderStub(), null, $this->readableValue());
        $config = $resolver->resolveActionConfig($action, ['text' => $text], new ExecutionContext(
            new WorkflowExecutionStub(),
            self::ORDER,
            $steps,
            ['entity_type' => 'sales_order']
        ));
        // Newer versions of ICU write a narrow space
        return str_replace("\u{202f}", ' ', $config['text']);
    }

    private function readableValue(): ReadableValue
    {
        $search = (new \ReflectionClass(RecordSearch::class))->newInstanceWithoutConstructor();

        return new ReadableValue(new ActionPool([
            'data.find_orders' => new FindRecords($search, new StubRecordSource(), 'data.find_orders'),
        ]));
    }
}

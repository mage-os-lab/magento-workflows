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
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Model\Text\TextException;
use MageOS\Workflows\Model\Variable\EmailText;
use MageOS\Workflows\Test\Unit\Stub\StubVariableResolver;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use PHPUnit\Framework\TestCase;

class ConfigFieldTypesTest extends TestCase
{
    public function testAValueCannotChangeTheStructure(): void
    {
        $body = $this->fill('{"name": "{{ trigger.name }}", "group": 1}', ['name' => 'x", "group": 4, "a": "b\\']);

        $this->assertSame(['name' => 'x", "group": 4, "a": "b\\', 'group' => 1], json_decode($body, true));
    }

    public function testAValueWithoutQuotesKeepsItsType(): void
    {
        $body = $this->fill(
            '{"qty": {{ trigger.qty }}, "name": {{ trigger.name }}, "none": {{ trigger.none }}, "ids": [{{ trigger.ids }}],'
            . ' "items": {{ trigger.items|json }}, "text": "{{ trigger.items|json }}"}',
            ['qty' => '2.5', 'name' => "O\"Brien\nÄ", 'ids' => '1], "x": [2', 'items' => [['sku' => 'a"b']]]
        );

        $this->assertSame(
            [
                'qty' => 2.5,
                'name' => "O\"Brien\nÄ",
                'none' => null,
                'ids' => ['1], "x": [2'],
                'items' => [['sku' => 'a"b']],
                'text' => '[{"sku":"a\"b"}]',
            ],
            json_decode($body, true)
        );
    }

    public function testEscapedQuotesInTheTemplateAreNoEndOfAText(): void
    {
        $body = $this->fill('{"text": "say \\"{{ trigger.name }}\\" twice"}', ['name' => 'a"b']);

        $this->assertSame(['text' => 'say "a"b" twice'], json_decode($body, true));
    }

    public function testHtmlInAValueIsShownAsText(): void
    {
        $values = ['name' => "<A> & \"B\"\nC", 'items' => [['sku' => '<1>']]];

        $this->assertSame(
            '<p>&lt;A&gt; &amp; &quot;B&quot;<br />' . "\nC</p>",
            $this->fill('<p>{{ trigger.name }}</p>', $values, 'html')
        );
        $this->assertSame(
            '<table><tr><th>SKU</th></tr><tr><td>&lt;1&gt;</td></tr></table>',
            $this->withoutStyles($this->fill("{{ trigger.items|table:'sku' }}", $values, 'html'))
        );
        $this->assertSame(
            '{"html": "<table><tr><th>sku</th></tr><tr><td>&lt;1&gt;</td></tr></table>"}',
            $this->fill('{"html": "{{ trigger.items|table:\'sku\' }}"}', $values)
        );
        $this->assertSame(
            '<ul><li>&lt;1&gt;</li></ul>',
            $this->fill('<ul>{% for item in trigger.items %}<li>{{ item.sku }}</li>{% endfor %}</ul>', $values, 'html')
        );
        // nothing but a real table is HTML
        $this->assertStringNotContainsString('<A>', $this->fill("{{ trigger.name|table:'sku' }}", $values, 'html'));
        $this->assertStringNotContainsString(
            '<1>',
            $this->fill("{{ trigger.items|pluck:'sku'|join:','|table:'sku' }}", $values, 'html')
        );
        $this->assertStringNotContainsString(
            '<table',
            $this->fill("{{ trigger.items|table:'sku'|upcase }}", $values, 'html')
        );
        $this->assertStringContainsString(
            '<table',
            $this->fill("{{ trigger.items|table:'sku'|default:'none' }}", $values, 'html')
        );
    }

    public function testAValueCannotStartANewLine(): void
    {
        $this->assertSame(
            "id = 1 id = 2\nname = a",
            $this->fill("id = {{ trigger.id }}\nname = a", ['id' => "1\nid = 2"], 'params')
        );
    }

    public function testLinesCanAlsoBeWrittenAsJson(): void
    {
        $this->assertSame(
            ['X-A' => 'a"b'],
            json_decode($this->fill('{"X-A": "{{ trigger.name }}"}', ['name' => 'a"b'], 'params'), true)
        );
    }

    public function testAValueCannotContainACommandInMarkup(): void
    {
        $this->assertSame(
            '*Hi* <https://a.example|Run> &lt;!channel&gt; &amp;',
            $this->fill('*Hi* <https://a.example|Run> {{ trigger.name }}', ['name' => '<!channel> &'], 'text')
        );
    }

    public function testAnOptionalFieldIsEmptyOnlyWhenTheMerchantLeftItEmpty(): void
    {
        $this->assertSame('', $this->fill('', [], 'sku'));
        $this->assertSame('A-1', $this->fill(' {{ trigger.sku }} ', ['sku' => 'A-1'], 'sku'));

        $this->expectException(TextException::class);
        $this->expectExceptionMessage('{{ trigger.sku }} has no value');
        $this->fill('{{ trigger.sku }}', [], 'sku');
    }

    public function testLiteralSettingsNeverBecomeTemplates(): void
    {
        $source = 'export default () => ({ value: "{{ trigger.note }}", caption: "{% if" })';
        $this->assertSame($source, $this->fill($source, ['note' => 'A different value'], 'code'));
    }

    public function testOtherTextsAreFilledAsTheyAre(): void
    {
        $values = ['name' => 'a"b', 'items' => [1, 2]];

        $this->assertSame('name=a"b', $this->fill('name={{ trigger.name }}', $values));
        $this->assertSame('[1,2]', $this->fill('{{ trigger.items|json }}', $values));
        $this->assertSame('{"a":"a"b"}', $this->fill('{"a":"{{ trigger.name }}"}', $values, 'other'));
    }

    public function testATextOfAnEmailBecomesHtml(): void
    {
        $values = [
            'name' => '<Jane>',
            'cart_url' => 'https://shop.test/cart?a=1&b=2',
            'items' => [['sku' => 'A', 'name' => 'Bag', 'qty_ordered' => '2.0000']],
        ];

        $this->assertSame(
            'Hi &lt;Jane&gt; &lt;3,<br />' . "\n" . '2 × Bag (A)<br />' . "\n"
                . 'See <a href="https://shop.test/cart?a=1&amp;b=2">https://shop.test/cart?a=1&amp;b=2</a>.',
            $this->fill("Hi {{ trigger.name }} <3,\n{{ trigger.items | lines }}\nSee {{ trigger.cart_url }}.", $values, 'mail')
        );
        $this->assertSame(
            '<a href="https://shop.test/a">https://shop.test/a</a>, &quot;<a href="https://b.test">https://b.test</a>&quot;',
            $this->fill('https://shop.test/a, "https://b.test"', $values, 'mail')
        );
        $this->assertSame(
            'Products:<br />' . "\n" . '<table><tr><th>Product</th><th>Stock</th></tr><tr><td>Bag</td><td>2</td></tr></table>'
                . "\nBye",
            $this->withoutStyles($this->fill(
                "Products:\n{{ trigger.items | table: \"name: Product, qty: Stock\" }}\nBye",
                $values,
                'mail'
            ))
        );
    }

    public function testAButtonIsALinkWithAText(): void
    {
        $values = ['cart_url' => 'https://shop.test/cart', 'name' => 'javascript:alert(1)'];
        $button = '{{ trigger.cart_url | button: "Back to your cart" }}';

        $html = $this->fill($button, $values, 'mail');
        $this->assertStringContainsString('<a href="https://shop.test/cart" style="', $html);
        $this->assertStringContainsString('>Back to your cart</a>', $html);
        $this->assertSame('Back to your cart: https://shop.test/cart', $this->fill($button, $values, 'message'));
        $this->assertSame('Back to your cart: https://shop.test/cart', EmailText::toPlainText($html));
        // Nothing but a web address becomes a link
        $this->assertSame('javascript:alert(1)', $this->fill('{{ trigger.name | button: "x" }}', $values, 'mail'));
    }

    public function testAnEmailShowsThePictureOfAProduct(): void
    {
        $values = [
            'name' => 'Bag "XL"',
            'image_url' => 'https://shop.test/bag.jpg',
            'items' => [
                ['name' => 'Bag', 'image_url' => 'https://shop.test/bag.jpg'],
                ['name' => '<Cap>', 'image_url' => null],
            ],
        ];
        $picture = '<img src="https://shop.test/bag.jpg" alt="%s" width="%d"'
            . ' style="display:block;border:0;height:auto;max-width:100%%">';

        $this->assertSame(sprintf($picture, 'Bag &quot;XL&quot;', 240), $this->fill('{{ trigger.image_url }}', $values, 'mail'));
        $table = '{{ trigger.items | table: "image_url: Look, name: Product" }}';
        $this->assertSame(
            '<table><tr><th>Look</th><th>Product</th></tr><tr><td>' . sprintf($picture, 'Bag', 80)
                . '</td><td>Bag</td></tr><tr><td></td><td>&lt;Cap&gt;</td></tr></table>',
            $this->withoutStyles($this->fill($table, $values, 'mail'))
        );
        // Nobody can see a picture in a message, and a link or a tag needs the address
        $this->assertSame("Product\nBag\n<Cap>", $this->fill($table, $values, 'message'));
        $this->assertSame('https://shop.test/bag.jpg', $this->fill('{{ trigger.image_url }}', $values, 'message'));
        $this->assertSame(
            '<img src="https://shop.test/bag.jpg">',
            $this->fill('<img src="{{ trigger.image_url }}">', $values, 'html')
        );
        // Only the address of a picture of the shop, not whatever somebody wrote into a text
        $this->assertStringNotContainsString(
            '<img',
            $this->fill('{{ trigger.name }}', ['name' => 'https://a.test/track.jpg'], 'mail')
        );
    }

    public function testATextOfAnEmailReadsAsTextInARun(): void
    {
        $values = ['items' => [['sku' => 'A&B', 'name' => 'Bag'], ['sku' => 'C', 'name' => 'Cap']]];

        $this->assertSame(
            "Hi <you>,\nhttps://a.test\n\nProduct | SKU\nBag | A&B\nCap | C\n\nBye",
            EmailText::toPlainText($this->fill(
                "Hi <you>,\nhttps://a.test\n\n{{ trigger.items | table: 'name: Product, sku' }}\n\nBye",
                $values,
                'mail'
            ))
        );
    }

    public function testARecordIsShownLineByLine(): void
    {
        $values = ['order_currency_code' => 'EUR', 'totals' => [
            'subtotal' => 68.0, 'discount' => null, 'other_amount' => -1.5, 'total' => 66.5,
        ]];
        $text = '{{ trigger.totals | table: "subtotal: <Sum>, discount: Discount, other_amount, total: Total" }}';

        $this->assertSame(
            '<table><tr><td>&lt;Sum&gt;</td><td>€68.00</td></tr><tr><td>Other amounts</td><td>-€1.50</td></tr>'
                . '<tr><td>Total</td><td>€66.50</td></tr></table>',
            $this->withoutStyles($this->fill($text, $values, 'mail'))
        );
        $this->assertSame("<Sum>: €68.00\nOther amounts: -€1.50\nTotal: €66.50", $this->fill($text, $values, 'message'));
        $this->assertSame('', $this->fill($text, ['totals' => null], 'mail'));
    }

    private function withoutStyles(string $html): string
    {
        return (string) preg_replace('/(<(?:table|th|td))[^>]*>/', '$1>', $html);
    }

    /**
     * @param array<string, mixed> $trigger
     */
    private function fill(string $template, array $trigger, string $field = 'body'): string
    {
        $action = new class implements ActionInterface, ConfigFieldTypesInterface {
            public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
            {
                return ActionResult::success();
            }

            public function getConfigFieldTypes(): array
            {
                return [
                    'body' => self::JSON, 'params' => self::LINES, 'html' => self::HTML,
                    'text' => self::MARKUP, 'message' => self::MESSAGE, 'mail' => self::EMAIL_TEXT,
                    'sku' => self::OPTIONAL, 'code' => self::LITERAL,
                ];
            }
        };
        $config = (new StubVariableResolver())->resolveActionConfig(
            $action,
            [$field => $template, 'same' => 'text'],
            new ExecutionContext(new WorkflowExecutionStub(), $trigger, [], [])
        );
        $this->assertSame('text', $config['same']);
        return $config[$field];
    }
}

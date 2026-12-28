<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Text;

use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Model\Text\Filters;
use MageOS\Workflows\Model\Text\ShopFormat;
use MageOS\Workflows\Model\Text\TextException;
use MageOS\Workflows\Test\Unit\Stub\StubVariableResolver;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use PHPUnit\Framework\TestCase;

/**
 * Conditions, repeats and filters in texts
 */
class TextLogicTest extends TestCase
{
    private const TRIGGER = [
        'name' => 'anna müller',
        'total' => '120.5000',
        'refunded' => '0.0000',
        'coupon' => null,
        'status' => 'processing',
        'created_at' => '2026-12-24 10:00:00',
        'items' => [
            ['sku' => 'B', 'name' => 'Bag <large>', 'qty' => '2.0000', 'price' => '34.5'],
            ['sku' => 'A', 'name' => 'Ball', 'qty' => '1.0000', 'price' => '9'],
            ['sku' => 'C', 'name' => 'Bat', 'qty' => '0', 'price' => '100'],
        ],
        'bought' => [
            ['item_id' => '1', 'name' => 'Shirt'],
            ['item_id' => '2', 'parent_item_id' => '1', 'name' => 'Shirt M'],
            ['item_id' => '3', 'name' => 'Cap'],
        ],
        'tags' => 'vip, new,vip',
        'sparse' => [null, '', false, 0, 'test', null],
    ];

    private function resolve(string $text): string
    {
        $resolver = new StubVariableResolver();
        return $resolver->resolve($text, new ExecutionContext(new WorkflowExecutionStub('u', 1, 1), self::TRIGGER));
    }

    /**
     * @param array<string, string> $cases text => result
     */
    private function assertTexts(array $cases): void
    {
        foreach ($cases as $text => $expected) {
            $this->assertSame($expected, $this->resolve($text), $text);
        }
    }

    public function testConditions(): void
    {
        $if = static fn (string $condition): string => "{% if $condition %}yes{% else %}no{% endif %}";
        $this->assertTexts([
            $if('trigger.total > 100') => 'yes',
            $if('trigger.total >= 120.5') => 'yes',
            $if('trigger.status == "processing"') => 'yes',
            $if("trigger.status != 'complete'") => 'yes',
            $if('trigger.name contains "anna"') => 'yes',
            $if('trigger.items contains "A"') => 'yes',
            $if('trigger.coupon') => 'no',
            $if('trigger.refunded') => 'no',
            $if('trigger.items') => 'yes',
            $if('trigger.coupon == empty') => 'yes',
            $if('trigger.coupon != nil') => 'no',
            $if('trigger.total > 200 or trigger.status == "processing" and trigger.name') => 'yes',
            $if('trigger.total > 200 and trigger.status == "processing" or trigger.coupon') => 'no',
            $if('trigger.created_at < "2026-12-25"') => 'yes',
            '{% if trigger.coupon %}a{% elsif trigger.total > 100 %}b{% else %}c{% endif %}' => 'b',
            '{% if trigger.coupon %}a{% endif %}' => '',
            '{%- if trigger.total -%}  x  {%- endif -%}  !' => 'x!',
        ]);
    }

    public function testRepeats(): void
    {
        $this->assertTexts([
            '{% for i in trigger.items %}{{ i.sku }}{% endfor %}' => 'BAC',
            '{% for i in trigger.items limit: 2 %}{{ forloop.index }}{{ i.sku }}{% if forloop.last == false %}, {% endif %}{% endfor %}'
                => '1B, 2A',
            '{% for i in trigger.items offset:1 reversed %}{{ i.sku }}{% endfor %}' => 'CA',
            '{% for i in trigger.none %}x{% else %}nothing{% endfor %}' => 'nothing',
            '{% for i in trigger.items %}{% for j in trigger.items %}{% if i.sku == j.sku %}{{ j.sku }}{% endif %}{% endfor %}{% endfor %}{{ i.sku }}'
                => 'BAC',
            '{% for i in trigger.items %}{{ trigger.status | slice }}{% endfor %}' => str_repeat('processing', 3),
        ]);
    }

    public function testALineWithOnlyATagLeavesNoGap(): void
    {
        $text = "Items:\n{% for i in trigger.items %}\n  {% if i.qty > 0 %}\n- {{ i.sku }}\n  {% endif %}\n{% endfor %}\nBye";
        $this->assertSame("Items:\n- B\n- A\nBye", $this->resolve($text));
        $this->assertSame("a yes b", $this->resolve('a {% if trigger.total %}yes{% endif %} b'));
    }

    /**
     * The only way to ask "more than two products?" in an {% if %}
     */
    public function testSizeFirstAndLastOfAList(): void
    {
        $this->assertTexts([
            '{% if trigger.items.size > 2 %}many{% endif %}' => 'many',
            '{{ trigger.items.first.sku }}{{ trigger.items.last.sku }}' => 'BC',
            '{% for i in trigger.items limit: 1 %}{{ trigger.items.size }}{{ i.first }}{% endfor %}' => '3',
            '{{ trigger.name.size }}{{ trigger.none.first.sku }}{{ trigger.none.size }}' => '',
        ]);
    }

    /**
     * It used to print every placeholder of the text as it is
     */
    public function testATypoInALongTextOnlyAffectsItself(): void
    {
        $long = str_repeat('<p class="x">Hello</p>', 5000);
        $this->assertSame(
            '{% if trigger.name }}' . $long . 'anna müller',
            $this->resolve('{% if trigger.name }}' . $long . '{{ trigger.name }}')
        );
        $this->assertSame('ANNA MÜLLER', $this->resolve('{{ trigger.name' . str_repeat(' | upcase', 9000) . ' }}'));
    }

    public function testFilters(): void
    {
        $this->assertTexts([
            '{{ trigger.total | times: 0.1 | round: 2 }}' => '12.05',
            '{{ trigger.total | plus: 0.1 | minus: 0.6 }}' => '120',
            '{{ trigger.total | divided_by: 3 | round: 1 }}' => '40.2',
            '{{ trigger.total | divided_by: 0 }}' => '120.5000',
            '{{ trigger.name | plus: 1 }}' => 'anna müller',
            '{{ trigger.total | number:2 }}' => '120.50',
            "{{ trigger.total|number:'0' }}" => '121',
            '{{ trigger.name | capitalize }}' => 'Anna müller',
            '{{ trigger.name | upcase }}' => 'ANNA MÜLLER',
            '{{ trigger.name | replace: "anna", "eva" }}' => 'eva müller',
            '{{ trigger.name | truncate: 7 }}' => 'anna...',
            '{{ trigger.name | truncate: 4, "" }}' => 'anna',
            '{{ trigger.name | url_encode }}' => 'anna+m%C3%BCller',
            '{{ trigger.items.0.name | escape }}' => 'Bag &lt;large&gt;',
            '{{ trigger.items[1].name }}' => 'Ball',
            '{{ trigger.items | size }}' => '3',
            '{{ trigger.name | size }}' => '11',
            '{{ trigger.items | map: "sku" | sort | join: ", " }}' => 'A, B, C',
            '{{ trigger.items | sort: "price" | map: "price" | join: "<" }}' => '9<34.5<100',
            '{{ trigger.items | where: "sku", "A" | map: "name" | first }}' => 'Ball',
            '{{ trigger.items | where: "qty" | size }}' => '2',
            '{{ trigger.items | where: "qty", 1 | map: "sku" | join: "" }}' => 'A',
            '{{ trigger.items | map: "sku" | last }}' => 'C',
            // A configurable product is two rows in the database, but one thing the customer bought
            '{{ trigger.bought | map: "name" | join: ", " }}' => 'Shirt, Cap',
            '{{ trigger.bought | size }}' => '2',
            '{{ trigger.bought | map: "name" | json }}' => '["Shirt","Cap"]',
            '{{ trigger.bought | json }}' => '[{"item_id":"1","name":"Shirt"},'
                . '{"item_id":"2","parent_item_id":"1","name":"Shirt M"},{"item_id":"3","name":"Cap"}]',
            '{{ trigger.items | sum: "price" }}' => '143.5',
            '{{ trigger.tags | split: "," | size }}' => '3',
            '{{ trigger.items | map: "qty" | uniq | size }}' => '3',
            '{{ trigger.created_at | plus_days: 3 }}' => '2026-12-27 10:00:00',
            '{{ trigger.created_at | minus_days: 1 | date: "d.m.Y" }}' => '23.12.2026',
            '{{ trigger.created_at | date_plus: "2 weeks" | date: "%Y-%m-%d" }}' => '2027-01-07',
            '{{ trigger.created_at | date_minus: "P1Y" }}' => '2025-12-24 10:00:00',
            '{{ trigger.created_at | date_plus: 3600 }}' => '2026-12-24 11:00:00',
            '{{ trigger.created_at | date_plus: "a lot" }}' => '2026-12-24 10:00:00',
            '{{ "now" | date: "Y" }}' => date('Y'),
            '{{ trigger.coupon | default: "none" }}' => 'none',
        ]);
    }

    public function testTextFiltersPreserveUnicodeAndDoNotInterpretReplacements(): void
    {
        $this->assertTexts([
            '{{ "  A  " | lstrip | append: "!" }}' => 'A  !',
            '{{ "  A  " | rstrip | prepend: "!" }}' => '!  A',
            '{{ "da-da-da" | remove_first: "da" }}' => '-da-da',
            '{{ "da-da-da" | remove_last: "da" }}' => 'da-da-',
            '{{ "a.b.c" | replace_first: ".", "$1" }}' => 'a$1b.c',
            '{{ "müller müller" | replace_last: "ü", "u" }}' => 'müller muller',
            '{{ "müller" | slice: 1 }}' => 'ü',
            '{{ "Crème 🍋" | slice: -2, 2 }}' => ' 🍋',
            '{{ "ABC" | slice: -5, 2 }}' => '',
            '{{ "ABC" | slice: "oops" }}' => 'ABC',
            '{{ "Three   different words" | truncatewords: 2, "…" }}' => 'Three different…',
            '{{ "Two words" | truncatewords: 2 }}' => 'Two words',
            '{{ "A &amp; B <x>" | escape_once | escape_once }}' => 'A &amp; B &lt;x&gt;',
            '{{ "M%C3%BCnchen+%2B+Berlin" | url_decode }}' => 'München + Berlin',
            '{{ "%FF" | url_decode }}' => '%FF',
        ]);
        $this->assertFalse((new Filters())->writesHtml('escape_once', ['raw'], true));
        $this->assertTrue((new Filters())->writesHtml('escape_once', 'text', true));
        $this->assertSame('NameTown', $this->resolve("{{ \"Name\r\nTown\" | strip_newlines }}"));
    }

    public function testListsCanBeCombinedSelectedAndSearched(): void
    {
        $this->assertTexts([
            '{{ trigger.items | slice: -2, 2 | map: "sku" | join: "/" }}' => 'A/C',
            '{{ trigger.items | slice: -5, 2 | size }}' => '0',
            '{{ trigger.items | slice: 1 | first | json }}' => '{"sku":"A","name":"Ball","qty":"1.0000","price":"9"}',
            '{{ trigger.sparse | compact | json }}' => '["",false,0,"test"]',
            '{{ trigger.items | concat: trigger.bought | size }}' => '5',
            '{{ trigger.items | concat: trigger.name | size }}' => '3',
            '{{ trigger.items | sort_natural: "price" | map: "sku" | join: "" }}' => 'CBA',
            '{{ trigger.items | find: "sku", "B" | json }}' => '{"sku":"B","name":"Bag <large>","qty":"2.0000","price":"34.5"}',
            '{{ trigger.items | find_index: "sku", "B" | default: "none" }}' => '0',
            '{{ trigger.items | find_index: "sku", "Z" | default: "none" }}' => 'none',
            '{{ trigger.items | has: "qty", 1 }}' => '1',
            '{{ trigger.items | has: "sku", "Z" | default: "no" }}' => 'no',
            '{{ trigger.items | reject: "qty" | map: "sku" | join: "" }}' => 'C',
            '{{ trigger.items | reject: "sku", "A" | map: "sku" | join: "" }}' => 'BC',
        ]);
    }

    public function testOversizedIntermediateListsAndJoinedOutputStopEarly(): void
    {
        $filters = new Filters();
        foreach ([
            ['split', str_repeat('x', 10001), ['']],
            ['concat', array_fill(0, 10000, 1), [[2]]],
            ['join', array_fill(0, 10000, 1), [str_repeat(' ', 201)]],
        ] as [$name, $value, $arguments]) {
            try {
                $filters->apply($name, $value, $arguments);
                $this->fail('Must stop ' . $name);
            } catch (TextException $e) {
                $this->assertTrue($e->getMessage() !== '');
            }
        }
    }

    public function testEncodingAndDigestsWorkOnTheExactText(): void
    {
        $this->assertTexts([
            '{{ "a b" | base64_encode }}' => 'YSBi',
            '{{ "ä ö" | base64_encode | base64_decode }}' => 'ä ö',
            '{{ "???" | base64_url_safe_encode }}' => 'Pz8_',
            '{{ "Pz8_" | base64_url_safe_decode }}' => '???',
            '{{ "ABC" | sha256 }}' => hash('sha256', 'ABC'),
            '{{ "ABC" | sha1 }}' => hash('sha1', 'ABC'),
            '{{ "ABC" | md5 }}' => hash('md5', 'ABC'),
        ]);
        if (in_array('blake3', hash_algos(), true)) {
            $this->assertSame(hash('blake3', 'ABC'), $this->resolve('{{ "ABC" | blake3 }}'));
        }
        foreach ([
            '{{ "invalid!" | base64_decode }}',
            '{{ "/w==" | base64_decode }}',
            '{{ trigger.items | sha256 }}',
            '{{ trigger.items | map: "sku" | sha256 }}',
            '{{ "ABC" | hmac_sha256: secrets.missing }}',
            '{{ "ABC" | hmac_sha256: "never-echo" }}',
            ...(!in_array('blake3', hash_algos(), true) ? ['{{ "ABC" | blake3 }}'] : []),
        ] as $template) {
            try {
                $this->resolve($template);
                $this->fail('Invalid input must fail before delivery.');
            } catch (TextException $e) {
                $this->assertFalse(str_contains($e->getMessage(), 'never-echo'));
            }
        }
    }

    public function testADayStaysTheSameDayInEveryTimeZone(): void
    {
        $filters = new Filters(new ShopFormat(new \DateTimeZone('America/Los_Angeles')));
        // Magento stores the end of a special price without a time zone, but created_at in UTC
        $this->assertSame('2026-12-26', $filters->apply('date', '2026-12-26 00:00:00', ['Y-m-d']));
        $this->assertSame('2026-12-26', $filters->apply('date', '2026-12-26', ['Y-m-d']));
        $this->assertSame('2026-12-25', $filters->apply('date', '2026-12-26 01:30:00', ['Y-m-d']));
    }

    public function testWhatIsNotLiquidStaysAsItIs(): void
    {
        foreach (['50{% off %}', '{{var order.name}}', '{{depend x}}a{{/depend}}', '{ { x } }', '{%', '{{ a b }}',
            '100 % {', '{{trigger.name | }}'] as $text) {
            $this->assertSame($text, $this->resolve($text));
        }
    }

    public function testBrokenTextsAreRefused(): void
    {
        foreach (['{% if trigger.total %}', '{% endif %}', '{% for x trigger.items %}{% endfor %}',
            '{% if trigger.total > %}{% endif %}', '{% if %}{% endif %}', '{% if a b %}{% endif %}',
            '{% if a %}{% else %}{% else %}{% endif %}', '{% for x in trigger.items %}{% endif %}',
            str_repeat('{% if a %}', 12) . str_repeat('{% endif %}', 12)] as $text) {
            try {
                $this->resolve($text);
                $this->fail('Must be refused: ' . $text);
            } catch (TextException $e) {
                $this->assertTrue($e->getMessage() !== '');
            }
        }
    }

    public function testRunawayTextsStop(): void
    {
        $loop = '{% for a in trigger.items %}';
        $tenTimes = ' | replace: "a", "aaaaaaaaaa"';
        foreach ([
            str_repeat($loop, 9) . 'x' . str_repeat('{% endfor %}', 9),
            '{{ "a"' . str_repeat($tenTimes, 12) . ' }}',
            '{{ "a"' . str_repeat(' | json', 23) . ' | truncate: 5 }}',
        ] as $text) {
            try {
                $this->resolve($text);
                $this->fail('Must stop: ' . $text);
            } catch (TextException $e) {
                $this->assertTrue($e->getMessage() !== '');
            }
        }
    }

    public function testANumberHasALimitOfDecimals(): void
    {
        $this->assertSame('1.500', $this->resolve('{{ "1.5" | number: 3 }}'));
        $this->assertTrue(strlen($this->resolve('{{ "1" | number: 999999999 }}')) < 100);
    }

    public function testATextCannotReachAnythingButTheRun(): void
    {
        $this->assertTexts([
            '{{ GLOBALS.x }}{{ this.secretsProvider }}{{ trigger.name.length }}' => '',
            '{% for x in secrets %}{{ x }}{% endfor %}' => '',
            '{{ "system" | system: "ls" }}' => 'system',
        ]);
    }
}

<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Test\Unit\Model\Execution;

use MageOS\Workflows\Model\Option\AbstractOptionSource;
use MageOS\Workflows\Model\Option\OptionSourcePool;
use MageOS\WorkflowsAdminUi\Model\Execution\ValueFormatter;
use MageOS\WorkflowsAdminUi\Test\Unit\Stub\ValueFormatterStub;
use PHPUnit\Framework\TestCase;

class ValueFormatterTest extends TestCase
{
    public function testDeclaredRowsKeepEveryColumnAndLimitTheSample(): void
    {
        $formatter = $this->formatter();
        $row = ['sku' => 'EX-1', 'qty' => 3, 'wrap' => false];
        $line = 'sku = EX-1 · qty = 3 · wrap = No';
        $this->assertSame("Yes\nNo", $formatter->formatDeclared([true, false]));
        $this->assertSame('[]', $formatter->formatDeclared([]));
        $this->assertSame('0', $formatter->formatDeclared(0));
        $this->assertSame(str_repeat($line . "\n", 10) . 'and 2 more', $formatter->formatDeclared(array_fill(0, 12, $row)));
    }

    private function formatter(): ValueFormatter
    {
        $groups = new class () extends AbstractOptionSource {
            public function getCode(): string
            {
                return 'groups';
            }

            protected function loadOptions(): array
            {
                return [['value' => '1', 'label' => 'General'], ['value' => '2', 'label' => 'Wholesale']];
            }
        };
        return new ValueFormatterStub(new OptionSourcePool(['groups' => $groups]));
    }

    public function testShowsTheLabelsOfChoices(): void
    {
        $formatter = $this->formatter();

        $this->assertSame('Yes', $formatter->format('1', ['type' => 'boolean']));
        $this->assertSame('No', $formatter->format(false));
        $this->assertSame('At once', $formatter->format('now', [
            'type' => 'select',
            'options' => [['value' => 'now', 'label' => 'At once']],
        ]));
        $this->assertSame(
            'General, Wholesale, 9',
            $formatter->format('1,2,9', ['type' => 'multiselect', 'options_search' => ['source' => 'groups']])
        );
        $this->assertSame('1,2', $formatter->format('1,2'));
    }

    public function testNamesRecordsInsteadOfDumpingThem(): void
    {
        $formatter = $this->formatter();

        $this->assertSame("#000000012\n#7\nJoust Bag\n24-MB01, Joust Bag\na@example.com", $formatter->format([
            ['entity_id' => 12, 'increment_id' => '000000012', 'customer_email' => 'a@example.com'],
            ['entity_id' => 7],
            ['entity_id' => 8, 'name' => 'Joust Bag'],
            ['entity_id' => 8, 'sku' => '24-MB01', 'name' => 'Joust Bag'],
            ['entity_id' => 9, 'email' => 'a@example.com'],
        ]));
    }

    public function testShowsWhatMattersAboutFoundRecords(): void
    {
        $formatter = $this->formatter();
        $mug = ['entity_id' => 8, 'sku' => '24-MB01', 'name' => 'Mug', 'qty' => '4.0000', 'record_type' => 'stock'];

        $this->assertSame('4 × Mug (24-MB01)', $formatter->formatRecords([$mug]));
        $lines = explode("\n", $formatter->formatRecords(array_fill(0, 12, $mug)));
        $this->assertSame([11, 'and 2 more'], [count($lines), end($lines)]);
        $this->assertSame('', $formatter->formatRecords([]));
    }

    public function testAnAnswerThatIsNoJsonSaysNothing(): void
    {
        $this->assertSame('', $this->formatter()->format(['parse_error' => true]));
        $this->assertStringContainsString('"ok"', $this->formatter()->format(['ok' => true]));
    }

    public function testShortensLongLists(): void
    {
        $lines = explode("\n", $this->formatter()->format(range(1, 25)));

        $this->assertCount(11, $lines);
        $this->assertSame('and 15 more', end($lines));
    }
}

<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Text;

use MageOS\Workflows\Model\Variable\EmailText;
use MageOS\Workflows\Model\Variable\ReadableValue;
use MageOS\Workflows\Model\Variable\ValueReader;

/**
 * Writes a list into a text, one line per entry or as a table:
 *
 *   {{ trigger.items | lines: "[qty] × [name] ([sku])" }}
 *   {{ steps.find.items | table: "name: Product, sku: SKU, qty: Stock" }}
 *
 * Without an argument both show what is usual for such entries.
 */
class ListLayout
{
    /** The first one whose fields the entries have */
    private const USUAL_LINES = [
        '[qty_ordered] × [name] ([sku])',
        '[qty] × [name] ([sku])',
        '[qty_requested] × [name] ([sku])',
        '[product_name] ([sku]): [quantity]',
        '[name] ([sku])',
        '[increment_id]: [customer_firstname] [customer_lastname], [grand_total]',
        '[increment_id]: [customer_email], [grand_total]',
        '[order_increment_id]: [customer_email]',
        '[increment_id]: [customer_email]',
        '[customer_email]: [grand_total]',
        '[firstname] [lastname] ([email])',
        '[order_number]: [holder_email], [balance]',
        '[name]: [coupon_code]',
        '[name]',
        '[title]',
    ];

    /** In this order, those that the entries have. The first of each row wins. */
    private const USUAL_COLUMNS = [
        ['increment_id'], ['order_increment_id'], ['product_name', 'name', 'title'], ['firstname'], ['lastname'],
        ['sku'], ['email', 'customer_email', 'holder_email'], ['qty_ordered', 'qty', 'quantity', 'qty_requested'],
        ['price', 'balance'],
        ['row_total', 'grand_total'], ['orders_count'], ['lifetime_sales'], ['status', 'status_label'],
        ['coupon_code'], ['source_name'],
    ];
    private const MAX_COLUMNS = 5;

    /** People say quantity, whatever the table calls it */
    private const SAME = [
        'qty' => ['qty_ordered', 'quantity', 'items_qty', 'total_qty', 'total_qty_ordered'],
        'name' => ['product_name', 'title'],
    ];

    private const TABLE = 'border-collapse:collapse;margin:8px 0';
    private const HEAD = 'padding:8px 12px;border-bottom:2px solid #cccccc;text-align:%s;vertical-align:bottom';
    private const CELL = 'padding:8px 12px;border-bottom:1px solid #e5e5e5;text-align:%s;vertical-align:top';
    private const PICTURE_WIDTH = 80;
    private const MAX_WIDTH = 40;
    /** Stands for a field without a value until the line is complete */
    private const NOTHING = "\x01";

    /**
     * @param array<int, string> $fields of an entry
     */
    public static function getUsualLine(array $fields): string
    {
        foreach (self::USUAL_LINES as $line) {
            preg_match_all('/\[(\w+)\]/', $line, $match);
            if (array_diff($match[1], $fields) === []) {
                return $line;
            }
        }
        $columns = self::getUsualFields($fields);
        return $columns === [] ? '' : '[' . implode('], [', array_slice($columns, 0, 3)) . ']';
    }

    /**
     * @param array<int, string> $fields of an entry
     * @param \Closure(string): string $getLabel
     */
    public static function getUsualColumns(array $fields, \Closure $getLabel): string
    {
        return implode(', ', array_map(
            static fn (string $field): string => $field . ': '
                . trim((string) preg_replace('/[\s,:"]+/', ' ', $getLabel($field))),
            self::getUsualFields($fields)
        ));
    }

    /**
     * "sku: SKU, qty" as [sku => SKU, qty => '']
     *
     * @return array<string, string>
     */
    public static function parseColumns(string $columns): array
    {
        $result = [];
        foreach (explode(',', $columns) as $column) {
            [$field, $label] = array_map('trim', explode(':', $column, 2)) + [1 => ''];
            if ($field !== '') {
                $result[$field] = $label;
            }
        }
        return $result;
    }

    /**
     * @param array<int, mixed> $list
     * @return string a line per entry, not escaped
     */
    public function renderLines(array $list, ?string $line, ?ValueReader $reader): string
    {
        $line = $line === null || $line === '' ? self::getUsualLine($this->getFieldsOf($list)) : $line;
        $lines = [];
        foreach ($list as $entry) {
            if (!is_array($entry)) {
                $lines[] = is_scalar($entry) ? (string) $entry : '';
                continue;
            }
            $text = (string) preg_replace_callback(
                '/\[(\w+(?:\.\w+)*)\]/',
                function (array $match) use ($entry, $reader): string {
                    $cell = trim((string) preg_replace('/\s+/', ' ', $this->getCell($entry, $match[1], $reader)));
                    return $cell === '' ? self::NOTHING : $cell;
                },
                $line
            );
            $lines[] = trim($this->removeGaps($text));
        }
        return implode("\n", array_filter($lines, static fn (string $text): bool => $text !== ''));
    }

    /**
     * What an entry doesn't have leaves no brackets and commas behind
     */
    private function removeGaps(string $text): string
    {
        $nothing = self::NOTHING;
        return (string) preg_replace(
            [
                "/\\s*\\($nothing\\)/",
                "/[\\s,:]*$nothing\$/",
                "/$nothing\\s*[,:]?\\s*/",
            ],
            '',
            (string) preg_replace("/$nothing(?:\\s*[,:]?\\s*$nothing)+/", $nothing, $text)
        );
    }

    /**
     * @param array<int, mixed> $list
     * @return string HTML
     */
    public function renderTable(array $list, ?string $columns, ?ValueReader $reader): string
    {
        $columns = $this->getColumns($list, $columns, $reader);
        if ($columns === [] || ($reader !== null && $list === [])) {
            return '';
        }
        $sides = $reader === null ? [] : array_map(
            fn (string $field): string => $this->isAmount($list, $field, $reader) ? 'right' : 'left',
            array_keys($columns)
        );
        $row = static fn (string $tag, array $cells, string $style): string => '<tr>' . implode('', array_map(
            static fn (string $cell, int $index): string => '<' . $tag
                . (isset($sides[$index]) ? ' style="' . sprintf($style, $sides[$index]) . '"' : '') . '>'
                . $cell . '</' . $tag . '>',
            $cells,
            array_keys($cells)
        )) . '</tr>';

        $html = $row('th', array_map(self::escape(...), array_values($columns)), self::HEAD);
        foreach ($list as $entry) {
            $cells = $this->getCells($entry, $columns, $reader);
            foreach (array_keys($columns) as $index => $field) {
                $cells[$index] = $cells[$index] !== '' && $this->isPicture($entry, $field, $reader)
                    ? EmailText::writePicture(
                        $cells[$index],
                        $this->getCell($entry, 'name', $reader),
                        self::PICTURE_WIDTH
                    )
                    : self::escape($cells[$index]);
            }
            $html .= $row('td', $cells, self::CELL);
        }
        // The attributes are for mail programs that ignore styles
        return ($reader === null
            ? '<table>'
            : '<table cellspacing="0" cellpadding="8" border="0" style="' . self::TABLE . '">') . $html . '</table>';
    }

    /**
     * A single record with a line per field, such as the totals of an order. Without those it doesn't have.
     *
     * @param array<string, mixed> $record
     * @param bool $useHtml as a table, otherwise as lines that aren't escaped
     */
    public function renderRecord(array $record, ?string $columns, ?ValueReader $reader, bool $useHtml): string
    {
        $labels = self::parseColumns((string) $columns) ?: array_fill_keys(array_keys($record), '');
        $lines = [];
        foreach ($labels as $field => $label) {
            $value = $this->getCell($record, (string) $field, $reader);
            if ($value === '') {
                continue;
            }
            $label = $label !== '' ? $label : ($reader?->getLabel((string) $field, $record) ?? (string) $field);
            if (!$useHtml) {
                $lines[] = $label . ': ' . $value;
                continue;
            }
            $weight = $field === 'total' ? ';font-weight:bold' : '';
            $lines[] = '<tr>' . implode('', array_map(
                static fn (string $cell, string $side): string => '<td style="' . sprintf(self::CELL, $side) . $weight . '">'
                    . htmlspecialchars($cell, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</td>',
                [$label, $value],
                ['left', 'right']
            )) . '</tr>';
        }
        if (!$useHtml || $lines === []) {
            return implode("\n", $lines);
        }
        return '<table cellspacing="0" cellpadding="8" border="0" style="' . self::TABLE . '">' . implode('', $lines)
            . '</table>';
    }

    /**
     * The same table where tags would be read as text
     *
     * @param array<int, mixed> $list
     */
    public function renderTextTable(array $list, ?string $columns, ?ValueReader $reader): string
    {
        $columns = array_filter(
            $this->getColumns($list, $columns, $reader),
            fn (string $field): bool => !$this->isPicture($list[0] ?? null, $field, $reader),
            ARRAY_FILTER_USE_KEY
        );
        if ($columns === [] || ($reader !== null && $list === [])) {
            return '';
        }
        $rows = [array_values($columns)];
        foreach ($list as $entry) {
            $rows[] = array_map(
                static fn (string $value): string => trim((string) preg_replace('/\s+/', ' ', $value)),
                $this->getCells($entry, $columns, $reader)
            );
        }
        if ($reader !== null) {
            $rows = $this->align($rows, array_map(
                fn (string $field): bool => $this->isAmount($list, $field, $reader),
                array_keys($columns)
            ));
        }
        $lines = array_map(static fn (array $cells): string => implode(' | ', $cells), $rows);

        return implode("\n", $reader === null ? $lines : array_map('rtrim', $lines));
    }

    /**
     * @param array<int, string[]> $rows
     * @param bool[] $isRight by column
     * @return array<int, string[]>
     */
    private function align(array $rows, array $isRight): array
    {
        foreach ($isRight as $index => $right) {
            $width = min(self::MAX_WIDTH, max(array_map(
                static fn (array $row): int => mb_strlen($row[$index]),
                $rows
            )));
            foreach ($rows as $number => $row) {
                $space = str_repeat(' ', max(0, $width - mb_strlen($row[$index])));
                $rows[$number][$index] = $right ? $space . $row[$index] : $row[$index] . $space;
            }
        }
        return $rows;
    }

    private function isPicture(mixed $entry, string $field, ?ValueReader $reader): bool
    {
        return is_array($entry)
            && $reader?->getKind($field, $entry[$field] ?? null, $entry) === ReadableValue::PICTURE;
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * @param array<int, mixed> $list
     */
    private function isAmount(array $list, string $field, ValueReader $reader): bool
    {
        $entry = is_array($list[0] ?? null) ? $list[0] : [];
        $field = $this->getRealField($entry, $field);

        return $reader->isAmount($field, $entry[$field] ?? null, $entry);
    }

    /**
     * @param array<int, mixed> $list
     * @return array<string, string> field => heading
     */
    private function getColumns(array $list, ?string $columns, ?ValueReader $reader): array
    {
        $entry = is_array($list[0] ?? null) ? $list[0] : [];
        $result = [];
        foreach (self::parseColumns((string) $columns) as $field => $label) {
            $result[$field] = $label !== '' ? $label : ($reader?->getLabel((string) $field, $entry) ?? (string) $field);
        }
        if ($result === [] && $reader !== null) {
            foreach (self::getUsualFields($this->getFieldsOf($list)) as $field) {
                $result[$field] = $reader->getLabel($field, $entry);
            }
        }
        return $result;
    }

    /**
     * @param array<string, string> $columns
     * @return string[]
     */
    private function getCells(mixed $entry, array $columns, ?ValueReader $reader): array
    {
        return array_map(
            fn (string $field): string => is_array($entry) ? $this->getCell($entry, $field, $reader) : '',
            array_keys($columns)
        );
    }

    /**
     * @param array<array-key, mixed> $entry
     */
    private function getCell(array $entry, string $field, ?ValueReader $reader): string
    {
        $field = $this->getRealField($entry, $field);
        $value = $entry;
        foreach (explode('.', $field) as $segment) {
            $value = is_array($value) ? ($value[$segment] ?? null) : null;
        }
        if (is_array($value)) {
            return '';
        }
        if ($reader !== null) {
            return $reader->read($field, $value, $entry);
        }
        return is_bool($value) ? ($value ? '1' : '') : (string) $value;
    }

    /**
     * @param array<array-key, mixed> $entry
     */
    private function getRealField(array $entry, string $field): string
    {
        foreach (array_key_exists($field, $entry) ? [] : self::SAME[$field] ?? [] as $same) {
            if (array_key_exists($same, $entry)) {
                return $same;
            }
        }
        return $field;
    }

    /**
     * @param array<int, mixed> $list
     * @return array<int, string>
     */
    private function getFieldsOf(array $list): array
    {
        return is_array($list[0] ?? null) ? array_map('strval', array_keys($list[0])) : [];
    }

    /**
     * @param array<int, string> $fields
     * @return array<int, string>
     */
    private static function getUsualFields(array $fields): array
    {
        $usual = [];
        foreach (self::USUAL_COLUMNS as $candidates) {
            $usual[] = array_values(array_intersect($candidates, $fields))[0] ?? null;
        }
        $usual = array_values(array_filter($usual));

        return array_slice($usual !== [] ? $usual : array_diff($fields, ['record_type']), 0, self::MAX_COLUMNS);
    }
}

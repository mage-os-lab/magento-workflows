<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCode\Model;

use MageOS\Workflows\Model\Engine\LoopItems;

/**
 * The script sees a named selection of values and must return the declared
 * shape. Neither map is a template. A scalar list uses "number[]" etc.
 * A list of rows declares its columns in one example object.
 */
class Contract
{
    private const MAX_BYTES = 5000;
    private const SCALARS = ['string', 'integer', 'number', 'boolean'];
    private const RESERVED = [
        'constructor', 'prototype', 'simulated', 'would', 'note', 'reason', 'console', 'parse_error',
    ];

    public function __construct(private readonly LoopItems $loops)
    {
    }

    /**
     * @return array<string, string>
     */
    public function inputs(mixed $json): array
    {
        $fields = $this->fields($json);
        foreach ($fields as $key => $path) {
            if (!$this->name($key, false) || !is_string($path) || !preg_match(
                '/^(?:(?:trigger|steps\.[\w-]+)(?:\.[\w-]+)+|workflow\.(?:id|name|version|entity_type))$/D',
                $path
            )) {
                throw new ScriptException((string) __(
                    'Give each input a name and choose a value from the start or an earlier step.'
                ));
            }
        }
        return $fields;
    }

    /**
     * @return array<string, string|array{0: array<string, string>}>
     */
    public function outputs(mixed $json): array
    {
        $fields = $this->fields($json);
        if ($fields === []) {
            throw new ScriptException((string) __('Declare at least one result.'));
        }
        foreach ($fields as $name => $type) {
            if (!$this->name($name) || !$this->isType($type)) {
                throw new ScriptException((string) __(
                    'Give each result a name and choose text, integer, number, boolean or a list of values or rows.'
                ));
            }
        }
        return $fields;
    }

    /**
     * @param array<string, mixed> $shape
     * @param array<string, mixed> $values
     */
    public function assertOutput(array $shape, array $values): void
    {
        if (array_diff_key($shape, $values) || array_diff_key($values, $shape)) {
            throw ScriptException::forReason('output');
        }
        foreach ($shape as $name => $type) {
            $value = $values[$name];
            if (is_string($type) && !str_ends_with($type, '[]')) {
                $this->assertScalar($type, $value);
                continue;
            }
            if (!is_array($value) || !array_is_list($value)) {
                throw ScriptException::forReason('output');
            }
            foreach ($value as $item) {
                if (is_string($type)) {
                    $this->assertScalar(substr($type, 0, -2), $item);
                } elseif (is_array($item)) {
                    $this->assertOutput($type[0], $item);
                } else {
                    throw ScriptException::forReason('output');
                }
            }
        }
    }

    private function assertScalar(string $type, mixed $value): void
    {
        $matches = match ($type) {
            'number' => is_int($value) || (is_float($value) && is_finite($value)),
            'integer' => is_int($value) && abs($value) <= 9007199254740991,
            'boolean' => is_bool($value),
            'string' => is_string($value),
            default => false,
        };
        if (!$matches) {
            throw ScriptException::forReason('output');
        }
    }

    /** @return array<string, mixed> */
    private function fields(mixed $json): array
    {
        if (is_string($json) && strlen($json) <= self::MAX_BYTES && str_starts_with(ltrim($json), '{')) {
            $map = json_decode($json, false, 6);
            if ($map instanceof \stdClass) {
                $fields = get_object_vars($map);
                foreach ($fields as $name => $type) {
                    if (is_array($type) && count($type) === 1 && $type[0] instanceof \stdClass) {
                        $fields[$name] = [get_object_vars($type[0])];
                    }
                }
                return $fields;
            }
        }
        throw new ScriptException((string) __('Enter a JSON object of up to 5,000 bytes.'));
    }

    private function name(int|string $name, bool $output = true): bool
    {
        return is_string($name) && preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,63}$/D', $name)
            && ($output ? !in_array($name, self::RESERVED, true) : !in_array($name, ['constructor', 'prototype'], true));
    }

    private function isType(mixed $type): bool
    {
        if (is_string($type)) {
            $scalar = str_ends_with($type, '[]') ? substr($type, 0, -2) : $type;
            return in_array($scalar, self::SCALARS, true);
        }
        if (!is_array($type) || !array_is_list($type) || count($type) !== 1 || !is_array($type[0]) || !$type[0]) {
            return false;
        }
        // A computed row is data. It cannot change which store record an action in a loop acts on.
        if ($this->loops->getRecordTypes($type[0]) !== []) {
            throw new ScriptException((string) __(
                'These columns identify shop records. Use a Get step to choose the records for a loop.'
            ));
        }
        foreach ($type[0] as $column => $kind) {
            if (!$this->name($column, false) || !in_array($kind, self::SCALARS, true)) {
                return false;
            }
        }
        return true;
    }
}

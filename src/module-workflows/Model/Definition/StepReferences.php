<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Definition;

use MageOS\Workflows\Model\Text\Parser;
use MageOS\Workflows\Model\Text\TextException;

/**
 * Paths into earlier results, grouped by the setting to fix in the editor.
 * See references.ts for the same rules in the canvas.
 */
class StepReferences
{
    /**
     * @param array<string, mixed> $step
     * @param array<string, string> $aliases current and outer item paths, when checking row columns
     * @return array<string|int, string[]>
     */
    public static function byField(array $step, array $aliases = [], ?Parser $parser = null): array
    {
        $fields = (array) ($step['config'] ?? []);
        if (($step['action'] ?? '') === 'flow.run_code') {
            // The input map is the only link to the workflow. Source code is literal.
            $fields = ['inputs' => $fields['inputs'] ?? null];
        }
        if (isset($fields['report_mode']) && str_starts_with((string) ($step['action'] ?? ''), 'data.')) {
            unset($fields['query']); // A report query is literal.
        }
        if (isset($step['list'])) {
            $fields['list'] = $step['list'];
        }
        if (isset($step['conditions_serialized'])) {
            $fields['conditions'] = $step['conditions_serialized'];
        }
        foreach ((array) ($step['cases'] ?? []) as $index => $case) {
            $fields['case' . $index] = $case;
        }

        $paths = [];
        foreach ($fields as $field => $value) {
            $found = self::paths($value, $aliases, $parser);
            if ($found !== []) {
                $paths[$field] = array_unique($found);
            }
        }
        return $paths;
    }

    /**
     * @param array<string, string> $aliases
     * @return string[]
     */
    private static function paths(mixed $value, array $aliases, ?Parser $parser, int $depth = 0): array
    {
        if ($depth > 32) {
            return [];
        }
        if (is_string($value)) {
            if (!str_contains($value, 'steps.') && ($aliases === [] ||
                (!str_contains($value, 'item.') && !str_contains($value, 'loop.parent.')))
            ) {
                return [];
            }
            $value = trim($value);
            if (preg_match('/^[\w.-]+$/D', $value)) {
                return self::path($value, $aliases);
            }
            $json = in_array($value[0], ['[', '{'], true) ? json_decode($value, true, 32) : null;
            if (is_array($json)) {
                return self::paths($json, $aliases, $parser, $depth + 1);
            }
            try {
                return self::inText(($parser ?? new Parser())->parse($value), $aliases);
            } catch (TextException) {
                return []; // TextCheck names the malformed tag.
            }
        }
        $paths = [];
        if (is_array($value)) {
            foreach ($value as $item) {
                array_push($paths, ...self::paths($item, $aliases, $parser, $depth + 1));
            }
        }
        return $paths;
    }

    /**
     * Bind local loop names to a representative row. Use the same parsed tags as the renderer
     * so quoted literals and a local variable called "item" cannot look like workflow fields.
     *
     * @param array<int, mixed> $nodes
     * @param array<string, string> $aliases
     * @return string[]
     */
    private static function inText(array $nodes, array $aliases): array
    {
        $paths = [];
        $collect = static function (mixed $operand) use (&$paths, $aliases): void {
            if (is_string($operand)) {
                array_push($paths, ...self::path($operand, $aliases));
            }
        };
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            if ($node[0] === 'for') {
                $source = self::path($node[2], $aliases);
                $locals = [$node[1] => isset($source[0]) ? $source[0] . '.0' : ''] + $aliases;
                array_push($paths, ...$source, ...self::inText($node[4], $locals), ...self::inText($node[5], $aliases));
            } elseif ($node[0] === 'if') {
                foreach ($node[1] as [$test, $body]) {
                    if ($test !== null) {
                        array_walk_recursive($test, $collect);
                    }
                    array_push($paths, ...self::inText($body, $aliases));
                }
            } elseif ($node[0] === 'output') {
                $collect($node[1]);
                foreach ($node[2] as [, $arguments]) {
                    array_walk_recursive($arguments, $collect);
                }
            }
        }
        return $paths;
    }

    /**
     * @param array<string, string> $aliases
     * @return string[]
     */
    private static function path(string $path, array $aliases): array
    {
        $path = (string) preg_replace('/\[(\d+)\]/', '.$1', $path);
        foreach ($aliases as $name => $source) {
            if (str_starts_with($path, $name . '.')) {
                $path = $source . substr($path, strlen($name));
                break;
            }
        }
        return str_starts_with($path, 'steps.') ? [$path] : [];
    }
}

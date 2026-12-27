<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Definition;

/**
 * Paths into earlier results, grouped by the setting to fix in the editor.
 * See references.ts for the same rules in the canvas.
 */
class StepReferences
{
    /**
     * @param array<string, mixed> $step
     * @return array<string|int, string[]>
     */
    public static function byField(array $step): array
    {
        $fields = (array) ($step['config'] ?? []);
        if (($step['action'] ?? '') === 'flow.run_code') {
            // The input map is the only link to the workflow. Source code is literal.
            $fields = ['inputs' => $fields['inputs'] ?? null];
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
            $found = self::paths($value);
            if ($found !== []) {
                $paths[$field] = array_unique($found);
            }
        }
        return $paths;
    }

    /** @return string[] */
    private static function paths(mixed $value, int $depth = 0): array
    {
        if ($depth > 32) {
            return [];
        }
        $paths = [];
        if (is_string($value) && str_contains($value, 'steps.')) {
            $value = trim($value);
            if (preg_match('/^steps\.[\w.-]+$/D', $value)) {
                return [$value];
            }
            $json = in_array($value[0], ['[', '{'], true) ? json_decode($value, true, 32) : null;
            if (is_array($json)) {
                return self::paths($json, $depth + 1);
            }
            preg_match_all('/\{\{[^{}]*}}|\{%.*?%}/s', $value, $tags);
            foreach ($tags[0] as $tag) {
                // Ignore quoted text, such as a filter's default message.
                preg_match_all('/"[^"]*"|\'[^\']*\'|(?<![\w.-])(steps\.[\w.-]+)/', $tag, $matches);
                array_push($paths, ...array_filter($matches[1]));
            }
        } elseif (is_array($value)) {
            foreach ($value as $item) {
                array_push($paths, ...self::paths($item, $depth + 1));
            }
        }
        return $paths;
    }
}

<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Model\Editor;

use MageOS\Workflows\Model\Trigger\TriggerPayload;

/**
 * Save a pointer to a record and explicit edits. Never store the result, customer
 * label, original event payload or any of the workflow's action settings.
 */
class ScenarioInput
{
    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|null
     */
    public static function read(array $input): ?array
    {
        $name = is_string($input['name'] ?? null) ? trim($input['name']) : '';
        $record = $input['record'] ?? null;
        $values = $input['values'] ?? [];
        $cases = $input['cases'] ?? null;
        if ($name === '' || mb_strlen($name) > 80 || !is_int($record) || $record < 1
            || !self::validFields($values)
        ) {
            return null;
        }
        if ($cases !== null) {
            if (!is_array($cases) || empty($cases['labels']) || !self::validFields($cases['labels'])) {
                return null;
            }
            foreach (['match', 'miss'] as $side) {
                if (!self::validFields($cases[$side] ?? null)
                    || count($cases[$side]) !== count($cases['labels'])
                    || array_diff_key($cases[$side], $cases['labels'])
                ) {
                    return null;
                }
            }
            $cases = array_intersect_key($cases, array_flip(['labels', 'match', 'miss']));
        }
        $test = compact('name', 'record', 'values', 'cases');
        return strlen(json_encode($test, JSON_THROW_ON_ERROR)) <= 8192 ? $test : null;
    }

    /**
     * Dot paths become nested objects in the editor. Keep the keys plain
     * and forbid aliases for the subject, scope and sensitive values.
     */
    private static function validFields(mixed $fields): bool
    {
        if (!is_array($fields) || count($fields) > 32) {
            return false;
        }
        foreach ($fields as $name => $value) {
            if (!is_string($name) || !is_string($value) || strlen($value) > 512 || strlen($name) > 128
                || !preg_match('/\A[a-z][a-z0-9_]*(?:\.[a-z][a-z0-9_]*){0,3}\z/i', $name)
            ) {
                return false;
            }
            foreach (explode('.', strtolower($name)) as $key) {
                if (in_array($key, TriggerPayload::SENSITIVE_KEYS, true)
                    || in_array($key, ['prototype', 'constructor', 'entity_id', 'customer_id', 'store_id', 'website_id'], true)
                    || preg_match('/(?:^|_)(?:password|token|key|secret|authorization)(?:_|$)/', $key)
                ) {
                    return false;
                }
            }
        }
        return true;
    }
}

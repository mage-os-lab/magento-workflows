<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTags\Model;

use MageOS\Tags\Model\TagNames;

/**
 * Finds the tags a workflow names in its steps and conditions
 */
class WorkflowTags
{
    /** Conditions whose value is one or more tags */
    private const ATTRIBUTES = ['tags', 'trigger.tag'];

    public function __construct(
        private readonly TagNames $tagNames
    ) {
    }

    /**
     * @param string $json steps or conditions of a workflow
     * @return array<string, string> key => name as written in the workflow
     */
    public function find(string $json): array
    {
        $data = json_decode($json, true);

        return is_array($data) ? $this->collect($data) : [];
    }

    /**
     * @param array<int|string, mixed> $data
     * @return array<string, string>
     */
    private function collect(array $data): array
    {
        $isCondition = in_array($data['attribute'] ?? null, self::ATTRIBUTES, true);
        $tags = [];
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $tags += $this->collect($value);
            } elseif (is_string($value) && ($key === 'tags' || ($isCondition && $key === 'value'))) {
                foreach (array_filter(array_map('trim', explode(',', $value))) as $name) {
                    $tags[$this->tagNames->getKey($name)] ??= $name;
                }
            } elseif (is_string($value) && str_starts_with($value, '{"')) {
                // The conditions of a step are JSON in the JSON
                $tags += $this->find($value);
            }
        }
        return $tags;
    }
}

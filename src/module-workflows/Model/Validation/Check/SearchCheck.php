<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Validation\Check;

use MageOS\Workflows\Api\ActionMetadataInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Action\FindRecords;
use MageOS\Workflows\Model\Search\LineItemSourceInterface;
use MageOS\Workflows\Model\Search\RecordSearch;
use MageOS\Workflows\Model\Search\SearchConditionMeta;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\Workflows\Model\Validation\ValidationSubject;

/**
 * Settings of the type "conditions" filter in the database. Conditions that can't run there are
 * refused when saving: filtering 100 of 5,000 records afterwards would give a
 * wrong result without anybody noticing.
 */
class SearchCheck implements CheckInterface
{
    public const CODE_SEARCH_INVALID = 'SEARCH_INVALID';
    public const CODE_SEARCH_LIMIT = 'SEARCH_LIMIT';
    public const CODE_LIST_REQUIRED = 'SEARCH_LIST_REQUIRED';

    public function __construct(
        private readonly ActionPool $actionPool,
        private readonly SearchConditionMeta $searchConditionMeta,
        private readonly RecordSearch $search
    ) {
    }

    /**
     * @inheritDoc
     */
    public function check(ValidationSubject $subject, ValidationContext $context): array
    {
        $messages = [];
        $steps = $subject->getDefinition()?->getSteps() ?? [];
        $counts = [];
        $withoutLines = [];
        foreach ($steps as $stepKey => $step) {
            $code = (string) ($step['action'] ?? '');
            $action = $this->actionPool->has($code) ? $this->actionPool->get($code) : null;
            if (!$action instanceof ActionMetadataInterface) {
                continue;
            }
            $stepKey = (string) $stepKey;
            $config = (array) ($step['config'] ?? []);
            $countOnly = $action instanceof FindRecords && FindRecords::countsOnly($config);
            if ($countOnly) {
                $counts[$stepKey] = true;
            } elseif ($action instanceof FindRecords && !$action->supportsResult($config)) {
                $messages[] = ValidationMessage::error(
                    self::CODE_SEARCH_INVALID,
                    (string) __('Choose records and total count or count only.'),
                    $stepKey
                );
            }
            if ($action instanceof FindRecords && $action->getSource() instanceof LineItemSourceInterface
                && !$countOnly && ($config['result'] ?? null) !== 'with_lines'
            ) {
                $withoutLines[$stepKey] = true;
            }
            foreach ($action->getConfigForm() as $field) {
                $source = ($field['type'] ?? '') === 'conditions'
                    ? $this->searchConditionMeta->getSource((string) ($field['entity'] ?? ''))
                    : null;
                $conditions = $config[$field['name'] ?? ''] ?? '';
                $problem = $source === null ? null : $this->search->getProblem(
                    $source,
                    is_string($conditions) ? $conditions : '[0]',
                    $action instanceof FindRecords && !$countOnly ? trim((string) ($config['sort'] ?? '')) : ''
                );
                if ($problem !== null) {
                    $messages[] = ValidationMessage::error(
                        self::CODE_SEARCH_INVALID,
                        $problem,
                        $stepKey
                    );
                }
            }
            if (!$action instanceof FindRecords || $countOnly) {
                continue;
            }
            $limit = trim((string) ($config['limit'] ?? ''));
            if ($limit !== '' && !str_contains($limit, '{{')
                && (!ctype_digit($limit) || $limit < 1 || $limit > RecordSearch::MAX_RECORDS)
            ) {
                $messages[] = ValidationMessage::error(
                    self::CODE_SEARCH_LIMIT,
                    (string) __('The maximum has to be a number from 1 to %1.', RecordSearch::MAX_RECORDS),
                    $stepKey
                );
            }
        }
        // A merchant can change the result after adding a second loop.
        $definition = $subject->getDefinition();
        foreach ($withoutLines === [] ? [] : $steps as $key => $step) {
            if (($step['type'] ?? '') !== 'foreach' || trim((string) ($step['list'] ?? '')) !== 'item.lines') {
                continue;
            }
            $outer = $definition->getLoopOf((string) $key);
            $list = $outer === null ? '' : trim((string) ($steps[$outer]['list'] ?? ''));
            if (preg_match('/^steps\.([a-zA-Z0-9_-]+)\.items$/D', $list, $match)
                && isset($withoutLines[$match[1]])
            ) {
                $messages[] = ValidationMessage::error(
                    self::CODE_LIST_REQUIRED,
                    (string) __('Choose “Records with line items and total count” in Get Orders before using this list.'),
                    (string) $key
                );
            }
        }
        if ($counts !== []) {
            foreach ($steps as $key => $step) {
                foreach ($this->recordReferences($step) as $source) {
                    if (isset($counts[$source])) {
                        $messages[] = ValidationMessage::error(
                            self::CODE_LIST_REQUIRED,
                            (string) __(
                                'This step needs records from "%1". Choose "Records and total count" there or use its count.',
                                $source
                            ),
                            (string) $key
                        );
                    }
                }
            }
        }
        return $messages;
    }

    /**
     * A merchant may switch to a count after adding a loop, a condition or a message.
     * Check the referenced step names once per consumer, including serialized conditions.
     *
     * @param array<string, mixed> $step
     * @return string[]
     */
    private function recordReferences(array $step): array
    {
        $references = [];
        array_walk_recursive($step, static function (mixed $value, mixed $key) use (&$references): void {
            if (!is_string($value) || !str_contains($value, 'steps.')) {
                return;
            }
            $paths = [];
            if (in_array($key, ['list', 'attribute'], true)) {
                $paths[] = $value;
            }
            preg_match_all('/\{\{[^}]*}}|\{%[^%]*%}|"attribute"\s*:\s*"[^"]+"/', $value, $tags);
            foreach (array_merge($paths, $tags[0]) as $tag) {
                preg_match_all('/\bsteps\.([\w-]+)\.(?:items|first)\b/', $tag, $matches);
                array_push($references, ...$matches[1]);
            }
        });
        return array_unique($references);
    }
}

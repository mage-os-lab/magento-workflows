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
        foreach ($subject->getDefinition()?->getSteps() ?? [] as $stepKey => $step) {
            $code = (string) ($step['action'] ?? '');
            $action = $this->actionPool->has($code) ? $this->actionPool->get($code) : null;
            if (!$action instanceof ActionMetadataInterface) {
                continue;
            }
            $stepKey = (string) $stepKey;
            $config = (array) ($step['config'] ?? []);
            foreach ($action->getConfigForm() as $field) {
                $source = ($field['type'] ?? '') === 'conditions'
                    ? $this->searchConditionMeta->getSource((string) ($field['entity'] ?? ''))
                    : null;
                $conditions = $config[$field['name'] ?? ''] ?? '';
                $problem = $source === null ? null : $this->search->getProblem(
                    $source,
                    is_string($conditions) ? $conditions : '[0]',
                    $action instanceof FindRecords ? trim((string) ($config['sort'] ?? '')) : ''
                );
                if ($problem !== null) {
                    $messages[] = ValidationMessage::error(
                        self::CODE_SEARCH_INVALID,
                        $problem,
                        $stepKey
                    );
                }
            }
            if (!$action instanceof FindRecords) {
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
        return $messages;
    }
}

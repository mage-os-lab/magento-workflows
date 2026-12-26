<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Model\Workflow;

use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Model\PlainLanguageRenderer;

/**
 * The earlier versions of a workflow, each described in a sentence.
 *
 * A version only has the steps and the conditions. The trigger and the record type
 * in the sentence are the current ones.
 */
class RevisionHistory
{
    public function __construct(
        private readonly PlainLanguageRenderer $plainLanguageRenderer
    ) {
    }

    /**
     * Plain-language sentence for the workflow's current (unarchived) state.
     */
    public function getCurrentSentence(WorkflowInterface $workflow): string
    {
        return $this->plainLanguageRenderer->render($workflow);
    }

    /**
     * @param array<int, array<string, mixed>> $revisionRows WorkflowRevision::getRevisions() rows
     * @return array<int, array{version: int, created_at: ?string, sentence: string}>
     */
    public function buildEntries(WorkflowInterface $workflow, array $revisionRows): array
    {
        $entries = [];
        foreach ($revisionRows as $row) {
            $entries[] = [
                'version' => (int) ($row['version'] ?? 0),
                'created_at' => isset($row['created_at']) ? (string) $row['created_at'] : null,
                'sentence' => $this->renderRevisionSentence($workflow, $row),
            ];
        }
        return $entries;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function renderRevisionSentence(WorkflowInterface $workflow, array $row): string
    {
        try {
            $conditions = $row['conditions_serialized'] ?? null;
            return $this->plainLanguageRenderer->renderFromFields(
                $workflow->getTriggerType(),
                $workflow->getTriggerRef(),
                $workflow->getEntityType(),
                $conditions !== null ? (string) $conditions : null,
                (string) ($row['definition'] ?? ''),
                $workflow->getFanOut(),
                $workflow->getAggregation()
            );
        } catch (\Throwable $e) {
            return (string) __('This version could not be read.');
        }
    }
}

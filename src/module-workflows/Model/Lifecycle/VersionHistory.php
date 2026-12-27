<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Lifecycle;

use Magento\Framework\Exception\NoSuchEntityException;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\ResourceModel\WorkflowDraft;
use MageOS\Workflows\Model\ResourceModel\WorkflowRevision;
use MageOS\Workflows\Model\Workflow;

/**
 * The versions of a workflow that were live, including the current one.
 */
class VersionHistory
{
    /** The newest ones. Each has a whole workflow in it. */
    private const MAX_VERSIONS = 100;

    public function __construct(
        private readonly WorkflowRepositoryInterface $workflowRepository,
        private readonly WorkflowRevision $revisionResource,
        private readonly WorkflowFields $fields,
        private readonly VersionSummary $summary,
        private readonly WorkflowDraft $draftResource
    ) {
    }

    /**
     * Newest first. The current version is only live while the workflow is on.
     *
     * @return array<int, array{version: int, createdAt: ?string, author: ?string, current: bool, live: bool,
     *     summary: string, changes: array<int, array<string, mixed>>, sameAs: ?int}> changes: see VersionSummary,
     *     sameAs: the version somebody went back to
     * @throws NoSuchEntityException
     */
    public function getList(int $workflowId): array
    {
        /** @var Workflow $workflow */
        $workflow = $this->workflowRepository->getById($workflowId);
        if ($workflow->getVersion() === 0) {
            return [];
        }
        $rows = $this->revisionResource->getRevisions($workflowId, null, self::MAX_VERSIONS);
        $isComplete = count($rows) < self::MAX_VERSIONS;
        $list = $contents = [];
        $newer = [
            'version' => $workflow->getVersion(),
            'applied_at' => $workflow->getData('applied_at'),
            'applied_by' => $workflow->getData('applied_by'),
            'fields' => $this->fields->read($workflow),
        ];
        // The oldest of too many has nothing to be compared with, so it is left out
        foreach ($isComplete ? [...$rows, null] : $rows as $row) {
            $older = $row === null ? null : [
                'version' => (int) $row['version'],
                'applied_at' => $row['applied_at'],
                'applied_by' => $row['applied_by'],
                'fields' => $this->fieldsOf($row, $workflow),
            ];
            // Older rows only know when they were replaced: that is when the next version went live
            $createdAt = $newer['applied_at'] ?? $row['created_at'] ?? $workflow->getData('created_at');
            $list[] = [
                'version' => $newer['version'],
                'createdAt' => $createdAt !== null ? WorkflowLifecycle::isoDate((string) $createdAt) : null,
                'author' => Author::getLabel($newer['applied_by']),
                'current' => $isCurrent = $newer['version'] === $workflow->getVersion(),
                'live' => $isCurrent && $workflow->getStatus() === WorkflowInterface::STATUS_ENABLED,
                'summary' => $older === null
                    ? (string) __('First version')
                    : $this->summary->describe($older['fields'], $newer['fields']),
                'changes' => $older === null
                    ? []
                    : $this->summary->getChanges($older['fields'], $newer['fields']),
            ];
            $contents[$newer['version']] = WorkflowFields::getFingerprint($newer['fields']);
            $newer = $older;
        }
        foreach ($list as $index => $entry) {
            // Newest first, so the older ones come later
            $older = array_filter(
                $contents,
                static fn (int $version): bool => $version < $entry['version'],
                ARRAY_FILTER_USE_KEY
            );
            $sameAs = array_search($contents[$entry['version']], $older, true);
            $list[$index]['sameAs'] = $sameAs === false ? null : $sameAs;
            if ($sameAs !== false) {
                $list[$index]['summary'] = (string) __('The same as version %1', $sameAs);
            }
        }
        return $list;
    }

    /**
     * Earlier drafts, newest first: what each one changed compared to the one before it,
     * and the oldest one compared to the live version
     *
     * @return array<int, array{id: int, createdAt: string, author: ?string, summary: string}>
     */
    public function getDrafts(int $workflowId): array
    {
        $drafts = $this->draftResource->getKept($workflowId);
        if ($drafts === []) {
            return [];
        }
        $workflow = $this->workflowRepository->getById($workflowId);
        $list = [];
        foreach ($drafts as $index => $draft) {
            $fields = $this->fields->normalize($draft['settings']);
            $older = isset($drafts[$index + 1])
                ? $this->fields->normalize($drafts[$index + 1]['settings'])
                : ($workflow->getVersion() > 0 ? $this->fields->read($workflow) : null);
            $steps = count((array) (json_decode($fields['definition'], true)['steps'] ?? []));
            $list[] = [
                'id' => $draft['draft_id'],
                'createdAt' => WorkflowLifecycle::isoDate($draft['updated_at']),
                'author' => Author::getLabel($draft['updated_by']),
                'summary' => $older !== null
                    ? $this->summary->describe($older, $fields)
                    : (string) ($steps === 1 ? __('1 step') : __('%1 steps', $steps)),
            ];
        }
        return $list;
    }

    /**
     * @return array<string, mixed> see WorkflowFields
     * @throws NoSuchEntityException
     */
    public function getDraftFields(int $workflowId, int $draftId): array
    {
        foreach ($this->draftResource->getKept($workflowId, $draftId) as $draft) {
            return $this->fields->normalize($draft['settings']);
        }
        throw new NoSuchEntityException(__('This draft no longer exists.'));
    }

    /**
     * @return array<string, mixed> see WorkflowFields
     * @throws NoSuchEntityException
     */
    public function getFields(int $workflowId, int $version): array
    {
        $workflow = $this->workflowRepository->getById($workflowId);
        if ($version > 0 && $version === $workflow->getVersion()) {
            return $this->fields->read($workflow);
        }
        foreach ($this->revisionResource->getRevisions($workflowId, $version) as $row) {
            return $this->fieldsOf($row, $workflow);
        }
        throw new NoSuchEntityException(__('Version %1 of this workflow no longer exists.', $version));
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function fieldsOf(array $row, WorkflowInterface $workflow): array
    {
        $settings = json_decode((string) $row['settings'], true);

        return $this->fields->normalize(
            is_array($settings) ? $settings : [
                // Rows from before all fields were archived
                'definition' => $row['definition'],
                'conditions_serialized' => (string) $row['conditions_serialized'],
                'website_ids' => $workflow->getWebsiteIds(),
            ] + $this->fields->read($workflow)
        );
    }
}

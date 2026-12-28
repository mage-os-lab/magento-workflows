<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Lifecycle;

use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Workflows\Api\Data\ValidationMessageInterface;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\ResourceModel\Workflow as WorkflowResource;
use MageOS\Workflows\Model\ResourceModel\WorkflowDraft;
use MageOS\Workflows\Model\Secrets\SecretReferences;
use MageOS\Workflows\Model\Validation\Check\StructuralCheck;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationContextResolver;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\Workflows\Model\Validation\ValidationSubject;
use MageOS\Workflows\Model\Validation\WorkflowValidator;
use MageOS\Workflows\Model\Workflow;
use MageOS\Workflows\Model\WorkflowFactory;
use MageOS\Workflows\Model\WorkflowIndex;

/**
 * Draft, live, on and off.
 *
 * mageos_workflow always holds what runs. Changes wait in a draft until they
 * are applied, which makes them the next version. A workflow that was never
 * live has version 0 and only its draft.
 *
 * The classic form, REST, the import and templates save the live workflow
 * directly. They leave a draft alone; applying it later warns that it is
 * older than the live version.
 */
class WorkflowLifecycle
{
    public const CODE_NAME_MISSING = 'NAME_MISSING';
    public const CODE_DRAFT_OUTDATED = 'DRAFT_OUTDATED';
    public const CODE_WEBSITE_MISSING = 'WEBSITE_MISSING';

    public function __construct(
        private readonly WorkflowRepositoryInterface $workflowRepository,
        private readonly WorkflowFactory $workflowFactory,
        private readonly WorkflowResource $workflowResource,
        private readonly WorkflowDraft $draftResource,
        private readonly WorkflowFields $fields,
        private readonly WorkflowValidator $validator,
        private readonly ValidationContextResolver $contextResolver,
        private readonly Author $author,
        private readonly StoreManagerInterface $storeManager,
        private readonly WorkflowIndex $workflowIndex,
        private readonly SecretReferences $secretReferences,
        private readonly WorkflowHistory $history
    ) {
    }

    /**
     * @return array{id: int, name: string, status: int, version: int, hasDraft: bool, updatedAt: string,
     *     updatedBy: ?string}
     * @throws NoSuchEntityException
     */
    public function getState(int $workflowId): array
    {
        /** @var Workflow $workflow */
        $workflow = $this->workflowRepository->getById($workflowId);
        $draft = $this->draftResource->get($workflowId);

        return [
            'id' => $workflowId,
            'name' => (string) ($draft['settings']['name'] ?? $workflow->getName()),
            'status' => $workflow->getStatus(),
            'version' => $workflow->getVersion(),
            'hasDraft' => $draft !== null,
            'updatedAt' => self::isoDate($this->changedAt($workflow, $draft)),
            'updatedBy' => Author::getLabel($draft['updated_by'] ?? $workflow->getData('applied_by')),
        ];
    }

    /**
     * What an editor should show: the draft, or else the live workflow.
     *
     * @return array<string, mixed> see WorkflowFields
     */
    public function getEditableFields(WorkflowInterface $workflow): array
    {
        $draft = $this->draftResource->get((int) $workflow->getWorkflowId());

        return $draft !== null ? $this->fields->normalize($draft['settings']) : $this->fields->read($workflow);
    }

    /**
     * Everything that still keeps the workflow from going live, plus warnings.
     *
     * @return ValidationMessageInterface[]
     */
    public function getMessages(int $workflowId): array
    {
        $workflow = $this->workflowRepository->getById($workflowId);
        $messages = $this->validate($this->getEditableFields($workflow), $workflow);
        $draft = $this->draftResource->get($workflowId);
        if ($draft !== null && $draft['base_version'] !== $workflow->getVersion()) {
            $messages[] = ValidationMessage::warning(self::CODE_DRAFT_OUTDATED, (string) __(
                'The live version is newer than what these changes are based on. Applying them replaces version %1. '
                . 'You can use it again from the version history.',
                $workflow->getVersion()
            ));
        }
        return $messages;
    }

    /**
     * The same for a workflow that isn't stored
     *
     * @param array<string, mixed> $fields see WorkflowFields
     * @return ValidationMessageInterface[]
     */
    public function check(array $fields): array
    {
        return $this->validate($fields, $this->workflowFactory->create());
    }

    /**
     * For stored keys, a test takes the same permission as saving
     *
     * @param array<string, mixed> $fields see WorkflowFields
     * @throws AuthorizationException
     */
    public function assertMayTest(array $fields, int $workflowId): void
    {
        $known = [];
        if ($workflowId > 0) {
            try {
                $known[] = $this->fields->read($this->workflowRepository->getById($workflowId));
                $known[] = $this->draftResource->get($workflowId)['settings'] ?? [];
            } catch (NoSuchEntityException) {
                $known = []; // deleted while it was open
            }
        }
        $this->secretReferences->assertMayChange($fields, ...$known);
    }

    /**
     * Everything is saved at once, so a mistake is final when the editor closes. That's why the first save of an
     * open editor puts the draft from before aside.
     *
     * @param array<string, mixed> $posted
     * @param string|null $session a random text for each open editor
     * @return int workflow ID, new for a new workflow
     * @throws EditConflictException
     * @throws \InvalidArgumentException when the posted definition can't be read
     */
    public function saveDraft(
        ?int $workflowId,
        array $posted,
        ?int $expectedVersion = null,
        ?string $expectedUpdatedAt = null,
        ?string $session = null
    ): int {
        $session = $session === null ? null : mb_substr($session, 0, 64);
        if (!$workflowId) {
            return $this->create($posted, null, $session);
        }
        return $this->inTransaction(function () use (
            $workflowId,
            $posted,
            $expectedVersion,
            $expectedUpdatedAt,
            $session
        ): int {
            $workflow = $this->lock($workflowId);
            $draft = $this->draftResource->get($workflowId);
            $this->assertUnchanged($workflow, $draft, $expectedVersion, $expectedUpdatedAt);
            $live = $this->fields->read($workflow);
            $fields = $this->fields->normalize($posted, $draft['settings'] ?? $live);
            $this->secretReferences->assertMayChange($fields, $live, $draft['settings'] ?? []);
            $former = $draft['session'] ?? null;
            if ($draft === null || $session === null || $session === $former) {
                return $this->storeDraft($workflow, $fields, $draft, session: $session ?? $former);
            }
            // The first save that changes something counts
            $isSame = WorkflowFields::isSame($fields, $this->fields->normalize($draft['settings']));
            $this->keepDraft($workflowId, $draft, $fields);

            return $this->storeDraft($workflow, $fields, $draft, session: $isSame ? $former : $session);
        });
    }

    /**
     * A new workflow that is off and exists as a draft only.
     *
     * @param array<string, mixed> $fields see WorkflowFields
     * @param string|null $aggregation has no field in the editor, so it isn't part of the draft
     * @return int workflow ID
     * @throws \InvalidArgumentException when the definition can't be read
     */
    public function create(array $fields, ?string $aggregation = null, ?string $session = null): int
    {
        $fields = $this->fields->normalize($fields);
        $this->secretReferences->assertMayChange($fields);

        return $this->inTransaction(function () use ($fields, $aggregation, $session): int {
            $workflow = $this->workflowFactory->create();
            $this->fields->writeHeader($fields, $workflow);
            $workflow->setStatus(WorkflowInterface::STATUS_DISABLED);
            $workflow->setVersion(0);
            $workflow->setDefinition(WorkflowFields::emptyDefinition());
            $workflow->setAggregation($aggregation);
            // Not through the repository: a new workflow is incomplete by nature
            $this->workflowResource->save($workflow);

            return $this->storeDraft($workflow, $fields, null, session: $session);
        });
    }

    /**
     * Copy a workflow, with changes that aren't live yet.
     *
     * @return int workflow ID of the copy
     */
    public function duplicate(int $workflowId): int
    {
        $workflow = $this->workflowRepository->getById($workflowId);
        $fields = $this->getEditableFields($workflow);
        $fields['name'] = (string) __('Copy of %1', $fields['name']);

        return $this->create($fields, $workflow->getAggregation());
    }

    /**
     * Put a former version or draft into the draft.
     *
     * @param array<string, mixed> $fields
     * @throws EditConflictException when a draft would be lost
     */
    public function restore(int $workflowId, array $fields, bool $force = false): void
    {
        $this->inTransaction(function () use ($workflowId, $fields, $force): int {
            $workflow = $this->lock($workflowId);
            $draft = $this->draftResource->get($workflowId);
            if ($draft !== null && !$force) {
                throw new EditConflictException(
                    self::isoDate($draft['updated_at']),
                    Author::getLabel($draft['updated_by'])
                );
            }
            $fields = $this->fields->normalize($fields);
            $this->secretReferences->assertMayChange(
                $fields,
                $this->fields->read($workflow),
                $draft['settings'] ?? []
            );
            if ($draft !== null) {
                $this->keepDraft($workflowId, $draft, $fields);
            }
            $this->storeDraft($workflow, $fields, $draft, true);
            if ($this->hasDraft($workflowId)) {
                $this->history->add($workflowId, WorkflowHistory::RESTORED);
            }
            return $workflowId;
        });
    }

    /**
     * Make the draft live as a new version, and turn the workflow on if asked.
     *
     * @throws IncompleteWorkflowException
     * @throws EditConflictException
     * @throws LocalizedException
     */
    public function apply(
        int $workflowId,
        bool $enable = false,
        ?int $expectedVersion = null,
        ?string $expectedUpdatedAt = null
    ): void {
        $this->inTransaction(function () use ($workflowId, $enable, $expectedVersion, $expectedUpdatedAt): int {
            $workflow = $this->lock($workflowId, $enable ? WorkflowInterface::STATUS_ENABLED : null);
            $draft = $this->draftResource->get($workflowId);
            $this->assertUnchanged($workflow, $draft, $expectedVersion, $expectedUpdatedAt);
            if ($draft === null && !$enable) {
                return $workflowId;
            }

            $fields = $draft !== null
                ? $this->fields->normalize($draft['settings'])
                : $this->fields->read($workflow);
            $messages = $this->validate($fields, $workflow);
            if (self::hasErrors($messages)) {
                throw new IncompleteWorkflowException($messages);
            }
            if ($draft !== null) {
                $fields['website_ids'] = $this->keepExistingWebsites($fields['website_ids']);
                $this->fields->write($fields, $workflow);
            }
            if ($enable) {
                $workflow->setStatus(WorkflowInterface::STATUS_ENABLED);
            }
            $this->workflowRepository->save($workflow);
            if ($draft !== null) {
                $this->draftResource->delete($workflowId);
            }
            return $workflowId;
        });
    }

    public function disable(int $workflowId): void
    {
        $this->inTransaction(function () use ($workflowId): int {
            $workflow = $this->lock($workflowId, WorkflowInterface::STATUS_DISABLED);
            $workflow->setStatus(WorkflowInterface::STATUS_DISABLED);
            $this->workflowRepository->save($workflow);
            return $workflowId;
        });
    }

    public function hasDraft(int $workflowId): bool
    {
        return $this->draftResource->get($workflowId) !== null;
    }

    /**
     * @throws LocalizedException when nothing would be left
     * @throws EditConflictException when changes would be lost that the person hasn't seen
     */
    public function discardDraft(
        int $workflowId,
        ?int $expectedVersion = null,
        ?string $expectedUpdatedAt = null
    ): void {
        $this->inTransaction(function () use ($workflowId, $expectedVersion, $expectedUpdatedAt): int {
            $workflow = $this->lock($workflowId);
            if ($workflow->getVersion() === 0) {
                throw new LocalizedException(
                    __('This workflow was never live, so there is nothing to go back to. Delete it instead.')
                );
            }
            $draft = $this->draftResource->get($workflowId);
            $this->assertUnchanged($workflow, $draft, $expectedVersion, $expectedUpdatedAt);
            if ($draft !== null) {
                $this->keepDraft($workflowId, $draft, $this->fields->read($workflow));
            }
            $this->deleteDraft($workflow);
            return $workflowId;
        });
    }

    public static function isoDate(string $utcDate): string
    {
        return gmdate('Y-m-d\TH:i:s\Z', (int) strtotime($utcDate . ' UTC'));
    }

    /**
     * @param array<string, mixed> $draft see WorkflowDraft::get()
     * @param array<string, mixed> $next what replaces it
     */
    private function keepDraft(int $workflowId, array $draft, array $next): void
    {
        $fields = $this->fields->normalize($draft['settings']);
        $isEmpty = empty(json_decode($fields['definition'], true)['steps']);
        $last = $this->draftResource->getKept($workflowId)[0]['settings'] ?? null;
        if (!$isEmpty && !WorkflowFields::isSame($fields, $next)
            && ($last === null || !WorkflowFields::isSame($fields, $this->fields->normalize($last)))
        ) {
            $this->draftResource->keep($workflowId, $draft);
        }
    }

    private function deleteDraft(Workflow $workflow): void
    {
        $workflowId = (int) $workflow->getWorkflowId();
        $this->draftResource->delete($workflowId);
        if ($workflow->getData('applied_at')) {
            $this->workflowResource->setChangedAt($workflowId, $workflow->getData('applied_at'));
        }
    }

    /**
     * What equals the live version is no draft, for example after an undo.
     *
     * @param array<string, mixed> $fields
     * @param array{base_version: int, updated_at: string}|null $previous
     */
    private function storeDraft(
        Workflow $workflow,
        array $fields,
        ?array $previous,
        bool $restart = false,
        ?string $session = null
    ): int {
        $workflowId = (int) $workflow->getWorkflowId();
        if ($workflow->getVersion() > 0 && WorkflowFields::isSame($fields, $this->fields->read($workflow))) {
            $this->deleteDraft($workflow);
            return $workflowId;
        }
        // Never the same second twice, or the next conflict check misses a save
        $time = max(time(), (int) strtotime($this->changedAt($workflow, $previous) . ' UTC') + 1);
        $changedAt = gmdate('Y-m-d H:i:s', $time);
        $this->draftResource->save(
            $workflowId,
            $fields,
            $previous !== null && !$restart ? $previous['base_version'] : $workflow->getVersion(),
            $changedAt,
            $this->author->getName(),
            $session
        );
        if ($workflow->getVersion() === 0) {
            $this->fields->writeHeader($fields, $workflow);
            $this->workflowResource->save($workflow);
        }
        $this->workflowResource->setChangedAt($workflowId, $changedAt);
        return $workflowId;
    }

    /**
     * @param array{updated_at: string, updated_by: ?string}|null $draft
     * @throws EditConflictException
     */
    private function assertUnchanged(
        Workflow $workflow,
        ?array $draft,
        ?int $expectedVersion,
        ?string $expectedUpdatedAt
    ): void {
        $changedAt = self::isoDate($this->changedAt($workflow, $draft));
        if (($expectedVersion === null || $expectedVersion === $workflow->getVersion())
            && ($expectedUpdatedAt === null || strtotime($expectedUpdatedAt) === strtotime($changedAt))
        ) {
            return;
        }
        // A newer live version matters more than the draft it would overwrite
        $byVersion = $expectedVersion !== null && $expectedVersion !== $workflow->getVersion();
        throw new EditConflictException(
            $byVersion ? self::isoDate($this->changedAt($workflow, null)) : $changedAt,
            Author::getLabel($byVersion || $draft === null ? $workflow->getData('applied_by') : $draft['updated_by'])
        );
    }

    /**
     * When the content last changed. Turning a workflow on or off doesn't count.
     *
     * @param array{updated_at: string}|null $draft
     */
    private function changedAt(Workflow $workflow, ?array $draft): string
    {
        return (string) ($draft['updated_at'] ?? $workflow->getData('applied_at') ?? $workflow->getData('updated_at')
            ?? '1970-01-01');
    }

    /**
     * @param array<string, mixed> $fields
     * @return ValidationMessageInterface[]
     */
    private function validate(array $fields, WorkflowInterface $workflow): array
    {
        $result = $this->validator->validate(
            new ValidationSubject(
                $fields['definition'],
                $fields['conditions_serialized'] ?: null,
                $fields['trigger_type'],
                $fields['trigger_ref'],
                $fields['entity_type'],
                WorkflowFields::fanOutJson($fields),
                true,
                $fields['website_ids']
            ),
            new ValidationContext(
                $this->contextResolver->resolve()->getAuthMode(),
                $workflow->getAggregation() !== null
                    ? ValidationContext::KIND_AGGREGATED
                    : ValidationContext::KIND_STANDARD,
                false,
                $fields['entity_type']
            )
        );
        $messages = $result->getMessages();
        if ($fields['name'] === '') {
            array_unshift($messages, ValidationMessage::error(
                self::CODE_NAME_MISSING,
                (string) __('Give the workflow a name.')
            ));
        }
        if ($fields['website_ids'] !== [] && $this->keepExistingWebsites($fields['website_ids']) === []) {
            // Without any website, it would run on every one
            $messages[] = ValidationMessage::error(
                self::CODE_WEBSITE_MISSING,
                (string) __('This workflow runs for a website that no longer exists. Choose where it runs.')
            );
        }
        // The parser's own words help nobody once the missing parts are named
        $named = array_values(array_filter(
            $messages,
            static fn ($message): bool => $message->getCode() !== StructuralCheck::CODE_DEFINITION_INVALID
        ));

        return self::hasErrors($named) ? $named : $messages;
    }

    /**
     * Drafts and former versions can name a website that was deleted since.
     *
     * @param int[] $websiteIds
     * @return int[]
     */
    private function keepExistingWebsites(array $websiteIds): array
    {
        return $websiteIds === []
            ? []
            : array_values(array_intersect($websiteIds, array_keys($this->storeManager->getWebsites())));
    }

    /**
     * @param ValidationMessageInterface[] $messages
     */
    private static function hasErrors(array $messages): bool
    {
        foreach ($messages as $message) {
            if ($message->getSeverity() === ValidationMessageInterface::SEVERITY_ERROR) {
                return true;
            }
        }
        return false;
    }

    /**
     * Load the workflow and keep others from saving it until we are done.
     */
    private function lock(int $workflowId, ?int $nextStatus = null): Workflow
    {
        $this->workflowResource->lock($workflowId, $nextStatus);
        /** @var Workflow $workflow */
        $workflow = $this->workflowRepository->getById($workflowId);

        return $workflow;
    }

    /**
     * @param callable(): int $work
     */
    private function inTransaction(callable $work): int
    {
        $connection = $this->workflowResource->getConnection();
        $connection->beginTransaction();
        try {
            $result = $work();
            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            throw $e;
        }
        // The repository cleaned it inside our transaction, when others still saw the old schedule
        $this->workflowIndex->clean();
        return $result;
    }
}

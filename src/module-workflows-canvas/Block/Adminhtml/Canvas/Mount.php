<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCanvas\Block\Adminhtml\Canvas;

use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Data\OptionSourceInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Module\Manager as ModuleManager;
use MageOS\Workflows\Api\ActionMetadataProviderInterface;
use MageOS\Workflows\Api\Data\ActionMetadataItemInterface;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\SecretMetadataProviderInterface;
use MageOS\Workflows\Api\TriggerMetadataProviderInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\WorkflowsCanvas\Model\I18n\PhraseCatalog;

/**
 * Builds the bootstrap config for the React canvas and exposes it as a single
 * JSON string. The template writes it into ONE data-* attribute on the mount
 * div — there is no inline <script>, no server-generated JS (CSP: Magento 2.4.7
 * admin ships Content-Security-Policy; a self-hosted IIFE bundle with no inline
 * script and no eval passes).
 *
 * Everything the read-only viewer needs to draw the graph is bootstrapped here
 * server-side (definition, action labels, trigger/entity labels, ACL grants,
 * the known schema version). Interactive overlays (execution steps, dry-run)
 * are fetched at runtime from same-origin, session-authed admin JSON endpoints
 * whose URLs are also in the config — never from a third-party origin.
 *
 * `approvalsAvailable` is bootstrapped the same way: Module\Manager reports
 * whether MageOS_WorkflowsApprovals is enabled, so the palette can gate the
 * "Approval gate" node the same way the server's save-time ApprovalCheck
 * (APPROVAL_MODULE_MISSING) gates authoring it — an enabled addon is what
 * binds the ApprovalTaskManagerInterface preference that check keys off, so
 * the two signals agree. Module presence is probed through the framework's
 * Module\Manager (not a DI seam) because neither optional package may depend
 * on the other, and the addon's di.xml cannot safely reference a canvas class
 * that may not be installed (docs/discovery/approval-gate.md §7: "renders
 * only when both optional packages are present").
 */
class Mount extends Template
{
    public function __construct(
        Context $context,
        private readonly WorkflowRepositoryInterface $workflowRepository,
        private readonly ActionMetadataProviderInterface $actionMetadataProvider,
        private readonly TriggerMetadataProviderInterface $triggerMetadataProvider,
        private readonly SecretMetadataProviderInterface $secretMetadataProvider,
        private readonly AuthorizationInterface $authorization,
        // Framework class, so this adds no module dependency: canvas keeps
        // depending only inward on module-workflows (docs/discovery/canvas.md
        // §1). Used solely to probe whether the optional approvals addon is
        // enabled — see the class docblock for why this is a module-presence
        // check rather than a nullable DI seam.
        private readonly ModuleManager $moduleManager,
        // Option lists for the canvas' workflow-settings panel. Typed to the
        // framework's OptionSourceInterface and bound in etc/adminhtml/di.xml
        // to the EXACT sources the classic admin form's selects use, so the two
        // authoring surfaces can never offer a different set of choices.
        private readonly OptionSourceInterface $entityTypeSource,
        private readonly OptionSourceInterface $triggerTypeSource,
        private readonly OptionSourceInterface $statusSource,
        private readonly OptionSourceInterface $websiteSource,
        // The canvas UI phrase map (English phrase => __() translation), so the
        // React bundle renders translated text while Magento's translation
        // pipeline stays the single authority (no client-side locale files).
        private readonly PhraseCatalog $phraseCatalog,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * The bootstrap config, JSON-encoded. Consumed by the bundle's mount-config
     * reader; see app/src/mount.ts.
     */
    public function getConfigJson(): string
    {
        $workflowId = (int) $this->getRequest()->getParam('workflow_id');
        $executionId = (int) $this->getRequest()->getParam('execution_id');
        $workflow = $this->loadWorkflow($workflowId);
        $entityType = $workflow !== null ? (string) $workflow->getEntityType() : null;

        $config = [
            'workflowId' => $workflowId ?: null,
            'executionId' => $executionId ?: null,
            // The highest schema version this engine understands. The mapping
            // layer refuses to edit a document declaring a higher schema
            // (read-only gate) — mirrors the server's enforced version list.
            'knownSchemaVersion' => Definition::SCHEMA_VERSION,
            'grants' => [
                'manage' => $this->authorization->isAllowed('MageOS_Workflows::manage'),
                'dryRun' => $this->authorization->isAllowed('MageOS_Workflows::dry_run'),
            ],
            'endpoints' => [
                'executionSteps' => $this->getUrl('mageos_workflows_canvas/data/executionSteps'),
                'dryRun' => $this->getUrl('mageos_workflows_canvas/data/dryRun'),
                // Same-origin admin JSON validate proxy (::manage, form key).
                'validate' => $this->getUrl('mageos_workflows_canvas/data/validate'),
                // Same-origin admin JSON option-source proxy (::view). Owned by
                // admin-ui, whose install form uses the same feed — one route,
                // not a per-surface copy of the same delegation.
                'options' => $this->getUrl('mageos_workflows/data/options'),
                // Every value a step can use, with labels and samples (::view;
                // real sample data needs ::dry_run).
                'variables' => $this->getUrl('mageos_workflows/data/variables'),
                // Same-origin admin JSON condition-metadata feed (::view), also
                // owned by admin-ui: the condition builder is metadata-driven,
                // so the server's condition classes (and any third-party class
                // registered in their DI pools) stay the single authority over
                // what the tree editor can offer.
                'conditionMeta' => $this->getUrl('mageos_workflows/data/conditionMeta'),
                // The EXISTING shared condition apply target (::manage, form
                // key) the classic form's slide-out already posts to: the canvas
                // slide-out posts the serialized tree here and commits the
                // normalized tree the controller echoes back (E1 seam,
                // docs/11-admin-ui.md).
                'conditions' => $this->getUrl('mageos_workflows/workflow/conditions'),
                // The EXISTING admin Save controller — the canvas has no save
                // path of its own (docs/discovery/canvas.md §4).
                'save' => $this->getUrl('mageos_workflows/workflow/save'),
            ],
            'formKey' => $this->getFormKey(),
            'workflow' => null,
            // Always emitted: editing a saved workflow needs the same lists the
            // new-workflow settings panel does.
            'workflowOptions' => $this->workflowOptions(),
            // English phrase => translated phrase for every t() call in the
            // app (Model/I18n/PhraseCatalog — kept in sync by the i18n
            // collector). The client falls back to English per phrase.
            'i18n' => $this->phraseCatalog->all(),
            'actions' => $this->actionLabels(),
            // Full palette/config metadata (Phase B). ACL-filtered for display
            // by the provider; the save path re-authorizes every action code.
            'actionsMeta' => $this->actionsMeta($entityType),
            'triggers' => $this->triggers(),
            // Secret NAMES only — values are write-only and never bootstrapped.
            'secrets' => $this->secretMetadataProvider->getSecretNames(),
            // Gates the "Approval gate" palette entry (docs/discovery/approval-gate.md
            // §7: canvas node metadata "renders only when both optional packages
            // are present"). A loaded definition's existing `approval` step still
            // renders/dry-runs regardless — this only controls whether NEW ones
            // may be authored, mirroring the save-time APPROVAL_MODULE_MISSING gate.
            'approvalsAvailable' => $this->moduleManager->isEnabled('MageOS_WorkflowsApprovals'),
        ];

        if ($workflow !== null) {
            $config['workflow'] = [
                'id' => (int) $workflow->getWorkflowId(),
                'name' => (string) $workflow->getName(),
                'status' => (int) $workflow->getStatus(),
                'entityType' => (string) $workflow->getEntityType(),
                'triggerType' => (string) $workflow->getTriggerType(),
                'triggerRef' => (string) $workflow->getTriggerRef(),
                'conditionsSerialized' => $workflow->getConditionsSerialized(),
                'loopGuardDepth' => (int) $workflow->getLoopGuardDepth(),
                'websiteIds' => array_values(array_map('intval', $workflow->getWebsiteIds())),
                'fanOutRelation' => $this->fanOutField($workflow->getFanOut(), 'relation'),
                'fanOutCap' => $this->fanOutField($workflow->getFanOut(), 'cap'),
                'definition' => $this->decodeDefinition($workflow->getDefinition()),
            ];
        } elseif ($config['grants']['manage']) {
            $config['workflow'] = $this->blankWorkflow();
        }

        return (string) json_encode($config, JSON_UNESCAPED_SLASHES);
    }

    /**
     * Canvas-first authoring: with no workflow_id a manager gets a BLANK
     * workflow document instead of null, which is what flips the React app out
     * of its read-only empty-viewer fallback (its editable gate is
     * `workflow.definition !== null`). A ::view-only admin still gets null —
     * there is nothing to view and nothing they may author.
     *
     * Field shapes mirror the loaded-workflow branch exactly, and the values
     * mirror the admin Save controller's own defaults for an absent field, so
     * saving an untouched blank stores what the classic "New Workflow" form
     * would have stored.
     *
     * `steps` is a stdClass rather than [], so it JSON-encodes as `{}`: the
     * definition's steps are a MAP keyed by step id, and an empty PHP array
     * would emit `[]` and change the document's type on the wire.
     *
     * @return array<string, mixed>
     */
    private function blankWorkflow(): array
    {
        return [
            'id' => 0,
            'name' => '',
            'status' => WorkflowInterface::STATUS_DISABLED,
            'entityType' => '',
            'triggerType' => WorkflowInterface::TRIGGER_TYPE_EVENT,
            'triggerRef' => '',
            'conditionsSerialized' => null,
            'loopGuardDepth' => 1,
            'websiteIds' => [],
            'fanOutRelation' => '',
            'fanOutCap' => '',
            'definition' => [
                'schema' => Definition::SCHEMA_VERSION,
                'steps' => new \stdClass(),
                'entry' => null,
            ],
        ];
    }

    /**
     * Option lists for the canvas' workflow-settings panel, projected from the
     * SAME option sources the classic admin form's selects use (bound in
     * etc/adminhtml/di.xml) — one catalogue, two surfaces.
     *
     * Deliberately no trigger_ref list: event refs are already bootstrapped in
     * `triggers`, and a schedule ref is a free-text cron expression.
     *
     * @return array<string, array<int, array{value: string, label: string}>>
     */
    private function workflowOptions(): array
    {
        return [
            'entityTypes' => $this->options($this->entityTypeSource),
            'triggerTypes' => $this->options($this->triggerTypeSource),
            'statuses' => $this->options($this->statusSource),
            'websites' => $this->options($this->websiteSource),
        ];
    }

    /**
     * Flatten one option source to {value, label} pairs. Values are stringified
     * so the client binds them to a <select> without int/string coercion bugs
     * (status is an int column, entity type a code); nested optgroups — which
     * none of the bound sources emit — are skipped rather than mangled.
     *
     * @return array<int, array{value: string, label: string}>
     */
    private function options(OptionSourceInterface $source): array
    {
        $options = [];
        foreach ($source->toOptionArray() as $option) {
            if (!is_array($option) || !isset($option['value']) || !is_scalar($option['value'])) {
                continue;
            }
            $label = $option['label'] ?? '';
            $options[] = [
                'value' => (string) $option['value'],
                // Labels are Phrase objects from __(), hence Stringable.
                'label' => is_scalar($label) || $label instanceof \Stringable ? (string) $label : '',
            ];
        }
        return $options;
    }

    private function loadWorkflow(int $workflowId): ?\MageOS\Workflows\Api\Data\WorkflowInterface
    {
        if ($workflowId <= 0) {
            return null;
        }
        try {
            return $this->workflowRepository->getById($workflowId);
        } catch (NoSuchEntityException $e) {
            return null;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeDefinition(?string $definitionJson): ?array
    {
        if ($definitionJson === null || trim($definitionJson) === '') {
            return null;
        }
        $decoded = json_decode($definitionJson, true);
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * code => {label, group} for the actions this admin may see, so node
     * summaries render without a round-trip and unregistered codes in the
     * definition can be flagged as degraded (error node).
     *
     * @return array<string, array{label: string, group: string}>
     */
    private function actionLabels(): array
    {
        $labels = [];
        foreach ($this->actionMetadataProvider->getActions() as $action) {
            $labels[$action->getCode()] = [
                'label' => $action->getLabel(),
                'group' => $action->getGroup(),
            ];
        }
        return $labels;
    }

    /**
     * Full palette + config-panel metadata (Phase B), scoped to the workflow's
     * entity type. The provider ACL-filters actions the current admin may not
     * author — a display convenience only; the save path is the real gate. The
     * per-action getConfigForm() JSON is decoded here so the client receives a
     * structured field list (never a string it would have to parse loosely).
     *
     * @return array<int, array<string, mixed>>
     */
    private function actionsMeta(?string $entityType): array
    {
        $meta = [];
        foreach ($this->actionMetadataProvider->getActions($entityType) as $action) {
            /** @var ActionMetadataItemInterface $action */
            $meta[] = [
                'code' => $action->getCode(),
                'label' => $action->getLabel(),
                'group' => $action->getGroup(),
                'applicableEntities' => array_values($action->getApplicableEntities()),
                'configForm' => $this->decodeConfigForm($action->getConfigForm()),
                'aclResource' => $action->getAclResource(),
                'outputFields' => (object) json_decode($action->getOutputFields(), true),
            ];
        }
        return $meta;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function decodeConfigForm(string $configFormJson): array
    {
        $decoded = json_decode($configFormJson, true);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Palette trigger section (grouped), projected from TriggerRegistry.
     *
     * @return array<int, array<string, mixed>>
     */
    private function triggers(): array
    {
        $triggers = [];
        foreach ($this->triggerMetadataProvider->getTriggers() as $trigger) {
            $triggers[] = [
                'event' => $trigger->getEvent(),
                'entity' => $trigger->getEntity(),
                'label' => $trigger->getLabel(),
                'group' => $trigger->getGroup(),
                'available' => $trigger->isAvailable(),
                'description' => $trigger->getDescription(),
            ];
        }
        return $triggers;
    }

    /**
     * Decode one field of the stored fan_out JSON ({relation, cap}) back into
     * the form's split fields, so a canvas save round-trips fan-out unchanged
     * through the admin Save controller (which reads fan_out_relation/_cap).
     */
    private function fanOutField(?string $fanOutJson, string $field): string
    {
        if ($fanOutJson === null || trim($fanOutJson) === '') {
            return '';
        }
        $decoded = json_decode($fanOutJson, true);
        if (!is_array($decoded) || !isset($decoded[$field])) {
            return '';
        }
        return (string) $decoded[$field];
    }
}

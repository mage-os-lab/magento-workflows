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
use MageOS\Workflows\Api\ActionMetadataInterface;
use MageOS\Workflows\Api\ActionMetadataProviderInterface;
use MageOS\Workflows\Api\Data\ActionMetadataItemInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\DescribesActionInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\NeedsSetupInterface;
use MageOS\Workflows\Api\ReturnsRecordsInterface;
use MageOS\Workflows\Api\SecretMetadataProviderInterface;
use MageOS\Workflows\Api\TriggerMetadataProviderInterface;
use MageOS\Workflows\Api\WorkflowExecutionRepositoryInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Editor\EditorConfigPool;
use MageOS\Workflows\Model\Execution\RunControl;
use MageOS\Workflows\Model\Lifecycle\Author;
use MageOS\Workflows\Model\Lifecycle\WorkflowLifecycle;
use MageOS\Workflows\Model\Secrets\SecretReferences;
use MageOS\Workflows\Model\Text\ShopFormats;
use MageOS\Workflows\Model\Trigger\TriggerNotes;
use MageOS\Workflows\Model\Webapi\ActionMetadataProvider;
use MageOS\Workflows\Model\Trigger\TriggerSettings;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\Workflows\Model\WorkflowExecution;
use MageOS\WorkflowsAdminUi\Model\Execution\RecordLinks;
use MageOS\WorkflowsAdminUi\Model\Option\CreateForms;
use MageOS\WorkflowsAdminUi\Model\OptionLabel;
use MageOS\WorkflowsAdminUi\Model\Source\ExecutionStatus;
use MageOS\WorkflowsCanvas\Model\I18n\PhraseCatalog;
use MageOS\WorkflowsCanvas\Model\TemplateSetup;

/**
 * The data the editor starts with, as JSON in an attribute of its element. Without an inline
 * script, because of the Content Security Policy.
 *
 * It has everything that is needed to draw the workflow. The steps of a run and
 * what only some forms need are fetched later from admin controllers.
 */
class Mount extends Template
{
    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly WorkflowRepositoryInterface $workflowRepository,
        private readonly ActionMetadataProviderInterface $actionMetadataProvider,
        private readonly TriggerMetadataProviderInterface $triggerMetadataProvider,
        private readonly SecretMetadataProviderInterface $secretMetadataProvider,
        private readonly AuthorizationInterface $authorization,
        private readonly ModuleManager $moduleManager,
        // The same lists as in the form, see etc/adminhtml/di.xml
        private readonly OptionSourceInterface $entityTypeSource,
        private readonly OptionSourceInterface $websiteSource,
        private readonly PhraseCatalog $phraseCatalog,
        private readonly WorkflowExecutionRepositoryInterface $executionRepository,
        private readonly WorkflowLifecycle $lifecycle,
        private readonly ActionPool $actionPool,
        private readonly TemplateSetup $templateSetup,
        private readonly ShopFormats $shopFormats,
        private readonly EditorConfigPool $editorConfigPool,
        private readonly RecordLinks $recordLinks,
        private readonly TriggerNotes $triggerNotes,
        private readonly CreateForms $createForms,
        private readonly RunControl $runControl,
        private readonly Author $author,
        private readonly TriggerSettings $triggerSettings,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Read by app/src/mountConfig.ts.
     */
    public function getConfigJson(): string
    {
        $executionId = (int) $this->getRequest()->getParam('execution_id');
        $execution = $this->loadExecution($executionId);
        $workflowId = $execution?->getWorkflowId() ?? (int) $this->getRequest()->getParam('workflow_id');
        $workflow = $this->loadWorkflow($workflowId);
        $template = (string) $this->getRequest()->getParam('template');
        $mayUseSecrets = $this->authorization->isAllowed(SecretReferences::ACL);

        $config = [
            'workflowId' => $workflowId ?: null,
            'executionId' => $executionId ?: null,
            'template' => !$workflowId && $template !== '' ? $this->templateSetup->get($template) : null,
            // The app only shows workflows of a newer version
            'knownSchemaVersion' => Definition::SCHEMA_VERSION,
            'grants' => [
                'manage' => $this->authorization->isAllowed('MageOS_Workflows::manage'),
                'dryRun' => $this->authorization->isAllowed('MageOS_Workflows::dry_run'),
                'enable' => $this->authorization->isAllowed('MageOS_Workflows::enable'),
                'run' => $this->authorization->isAllowed('MageOS_Workflows::manual_run'),
                'secrets' => $mayUseSecrets,
            ],
            'endpoints' => $this->endpoints($workflowId, $executionId, $mayUseSecrets),
            'formKey' => $this->getFormKey(),
            // Examples of dates and prices look like in the shop
            'shop' => $this->shopFormats->get(0)->toArray()
                + ['oneCurrency' => $this->shopFormats->hasOneCurrency()],
            // Tells own changes in another window from those of others
            'user' => $this->author->getName(),
            'workflow' => null,
            'workflowOptions' => $this->workflowOptions(),
            // The app has the English texts itself
            'i18n' => (object) array_filter(
                $this->phraseCatalog->all(),
                static fn (string $translated, string $text): bool => $translated !== $text,
                ARRAY_FILTER_USE_BOTH
            ),
            // The name of every action of the shop. A step that isn't here belongs to a missing extension.
            'actions' => (object) array_map(
                static fn (ActionMetadataInterface $action): array => [
                    'label' => $action->getLabel(),
                    'group' => $action->getGroup(),
                ],
                $this->actionPool->getMetadata()
            ),
            // The actions this person may use, with their forms. Saving checks it again.
            'actionsMeta' => $this->actionsMeta(),
            // All others, so everybody who may see the workflow can read its steps
            'actionsToRead' => $this->actionsToRead(),
            'triggers' => $this->triggers(),
            // Secret NAMES only — values are write-only and never bootstrapped.
            'secrets' => $this->secretMetadataProvider->getSecretNames(),
            'approvalsAvailable' => $this->moduleManager->isEnabled('MageOS_WorkflowsApprovals'),
        ];

        if ($workflow !== null) {
            $state = $this->lifecycle->getState($workflowId);
            // Changes that aren't live yet, or else the live workflow
            $fields = $this->lifecycle->getEditableFields($workflow);
            $config['workflow'] = $state + [
                'entityType' => $fields['entity_type'],
                'triggerType' => $fields['trigger_type'],
                'triggerRef' => $fields['trigger_ref'],
                'conditionsSerialized' => $fields['conditions_serialized'] ?: null,
                'loopGuardDepth' => $fields['loop_guard_depth'],
                'websiteIds' => $fields['website_ids'],
                'fanOutRelation' => $fields['fan_out_relation'],
                'fanOutCap' => (string) $fields['fan_out_cap'],
                'definition' => $this->decodeDefinition($fields['definition']),
                'aggregation' => json_decode((string) $workflow->getAggregation(), true),
                'openRuns' => $this->runControl->countUnfinished($workflowId),
            ];
            if ($execution === null && $config['grants']['manage']) {
                // What saving would say, without waiting for a change
                $config['messages'] = array_map(
                    ValidationMessage::toArray(...),
                    $this->lifecycle->getMessages($workflowId)
                );
            }
        } elseif (!$workflowId && !$executionId && $config['grants']['manage']) {
            $config['workflow'] = $this->blankWorkflow();
            // Whoever searches for a start may find a ready-made workflow
            $config['templates'] = $config['template'] === null ? $this->templateSetup->getList() : [];
        }

        if ($execution !== null && $workflow !== null) {
            // A run shows the steps as they were back then, not as they are now
            $config['workflow']['definition'] = $this->decodeDefinition($execution->getDefinitionSnapshot());
            $config['run'] = $this->describeRun($execution);
        }

        return (string) json_encode($this->editorConfigPool->extend($config), JSON_UNESCAPED_SLASHES);
    }

    /**
     * What the app asks and where it leads to. An empty address hides the
     * button. Every controller checks the permissions again.
     *
     * @return array<string, string>
     */
    private function endpoints(int $workflowId, int $executionId, bool $mayUseSecrets): array
    {
        return [
            'executionSteps' => $this->getUrl('mageos_workflows_canvas/data/executionSteps'),
            'options' => $this->getUrl('mageos_workflows/data/options'),
            'actionSetup' => !$executionId && $this->authorization->isAllowed('MageOS_Workflows::manage')
                ? $this->getUrl('mageos_workflows/data/actionSetup')
                : '',
            'variables' => $this->getUrl('mageos_workflows/data/variables'),
            'conditionMeta' => $this->getUrl('mageos_workflows/data/conditionMeta'),
            'saveJson' => $this->getUrl('mageos_workflows/workflow/saveJson'),
            'apply' => $this->getUrl('mageos_workflows/workflow/apply'),
            'toggle' => $this->getUrl('mageos_workflows/workflow/toggle'),
            'discardDraft' => $this->getUrl('mageos_workflows/workflow/discardDraft'),
            'versions' => $this->getUrl('mageos_workflows/workflow/versions'),
            'version' => $this->getUrl('mageos_workflows/workflow/version'),
            'restore' => $this->getUrl('mageos_workflows/workflow/restoreVersion'),
            'savedTests' => !$executionId && $this->authorization->isAllowed('MageOS_Workflows::manage')
                && $this->authorization->isAllowed('MageOS_Workflows::dry_run')
                ? $this->getUrl('mageos_workflows/data/savedTests')
                : '',
            'test' => $this->getUrl(
                'mageos_workflows/data/test',
                $workflowId ? ['workflow_id' => $workflowId] : []
            ),
            'entitySearch' => $this->getUrl('mageos_workflows/data/entitySearch'),
            // Schedules need the scheduler package
            'schedulePreview' => $this->moduleManager->isEnabled('MageOS_WorkflowsScheduler')
                ? $this->getUrl('mageos_workflows/data/schedulePreview')
                : '',
            'secretSave' => $mayUseSecrets ? $this->getUrl('mageos_workflows/secret/save') : '',
            'matchCount' => $this->getUrl('mageos_workflows/data/matchCount'),
            'list' => $this->getUrl('mageos_workflows/workflow/index'),
            'templates' => $this->getUrl('mageos_workflows/template/index'),
            'edit' => $this->getUrl('mageos_workflows_canvas/canvas/edit'),
            'runs' => $this->getUrl(
                'mageos_workflows/execution/index',
                $workflowId ? ['_query' => ['filters[workflow_id]' => $workflowId]] : []
            ),
            'runDetails' => $executionId
                ? $this->getUrl('mageos_workflows/execution/view', ['execution_id' => $executionId])
                : '',
            'runNow' => $this->getUrl('mageos_workflows_canvas/run/start'),
            'cancelRun' => $this->getUrl('mageos_workflows_canvas/run/cancel'),
            'cancelOpen' => $this->getUrl('mageos_workflows/execution/cancelOpen'),
            'retryNow' => $this->getUrl('mageos_workflows/execution/retryNow'),
            'pauseAll' => $this->getUrl('mageos_workflows/workflow/pauseAll'),
            'delete' => $this->getUrl('mageos_workflows/workflow/delete'),
            'duplicate' => $this->getUrl('mageos_workflows/workflow/duplicate'),
        ];
    }

    /**
     * @param WorkflowExecution $execution
     * @return array{id: int, status: string, startedAt: string, record: array{label: string, url: string}}
     */
    private function describeRun(WorkflowExecutionInterface $execution): array
    {
        $id = (int) $execution->getExecutionId();
        return [
            'id' => $id,
            // The order, customer or product it is about
            'record' => $this->recordLinks->get([[
                'execution_id' => $id,
                'entity_type' => $execution->getData('entity_type'),
                'entity_id' => (int) $execution->getEntityId(),
            ]])[$id],
            'status' => OptionLabel::resolve(new ExecutionStatus(), $execution->getStatus()),
            'startedAt' => $this->_localeDate->formatDateTime(
                new \DateTime((string) $execution->getTriggeredAt(), new \DateTimeZone('UTC')),
                \IntlDateFormatter::MEDIUM,
                \IntlDateFormatter::SHORT
            ),
        ];
    }

    /**
     * @return WorkflowExecution|null
     */
    private function loadExecution(int $executionId): ?WorkflowExecutionInterface
    {
        if ($executionId <= 0) {
            return null;
        }
        try {
            /** @var WorkflowExecution $execution */
            $execution = $this->executionRepository->getById($executionId);

            return $execution;
        } catch (NoSuchEntityException $e) {
            return null;
        }
    }

    /**
     * A new workflow, with the same defaults as Workflow\Save. Its steps are an
     * object in JSON, also without any.
     *
     * @return array<string, mixed>
     */
    private function blankWorkflow(): array
    {
        return [
            'id' => 0,
            'name' => '',
            'status' => WorkflowInterface::STATUS_DISABLED,
            // The strip above the grids asks for a workflow for orders, customers or products
            'entityType' => in_array(
                (string) $this->getRequest()->getParam('entity_type'),
                array_column($this->entityTypeSource->toOptionArray(), 'value'),
                true
            ) ? (string) $this->getRequest()->getParam('entity_type') : '',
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
     * @return array<string, array<int, array{value: string, label: string}>>
     */
    private function workflowOptions(): array
    {
        return [
            'entityTypes' => $this->options($this->entityTypeSource),
            'websites' => $this->options($this->websiteSource),
        ];
    }

    /**
     * Without groups. The values are strings, because the editor compares them.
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

    private function loadWorkflow(int $workflowId): ?WorkflowInterface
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
     * All actions, whatever record they work on: the trigger can be changed in
     * the editor, which then offers the matching ones.
     *
     * @return array<int, array<string, mixed>>
     */
    private function actionsMeta(): array
    {
        $meta = [];
        foreach ($this->actionMetadataProvider->getActions() as $action) {
            /** @var ActionMetadataItemInterface $action */
            $code = $action->getCode();
            $item = [
                'code' => $code,
                'label' => $action->getLabel(),
                'group' => $action->getGroup(),
                'applicableEntities' => array_values($action->getApplicableEntities()),
                'configForm' => $this->decodeConfigForm($action->getConfigForm()),
                'outputFields' => (object) json_decode($action->getOutputFields(), true),
                'description' => $action->getDescription(),
                'itemFields' => $this->itemFields($code),
            ];
            // Only ask about a service when somebody opens its step.
            if ($this->actionPool->has($code) && $this->actionPool->get($code) instanceof NeedsSetupInterface) {
                $item['checkSetup'] = true;
            }
            $meta[] = $item;
        }
        return $meta;
    }

    /**
     * The actions this person may not use, with what it takes to show the settings of a step
     *
     * @return array<int, array<string, mixed>>
     */
    private function actionsToRead(): array
    {
        $allowed = array_map(
            static fn (ActionMetadataItemInterface $action): string => $action->getCode(),
            $this->actionMetadataProvider->getActions()
        );
        $meta = [];
        foreach ($this->actionPool->getMetadata() as $action) {
            if (in_array($action->getCode(), $allowed, true)) {
                continue;
            }
            $meta[] = [
                'code' => $action->getCode(),
                'label' => $action->getLabel(),
                'group' => $action->getGroup(),
                'applicableEntities' => array_values($action->getApplicableEntities()),
                // Help is for those who fill in the form
                'configForm' => array_map(
                    static fn (array $field): array => array_diff_key($field, ['help' => 1, 'placeholder' => 1]),
                    ActionMetadataProvider::getForm($action)
                ),
                'outputFields' => (object) ($action instanceof DescribesOutputInterface
                    ? $action->getOutputFields()
                    : []),
                'description' => $action instanceof DescribesActionInterface ? $action->getDescription() : '',
                'itemFields' => $this->itemFields($action->getCode()),
            ];
        }
        return $meta;
    }

    /**
     * For steps that return a list for a loop to go through
     */
    private function itemFields(string $code): object
    {
        $action = $this->actionPool->has($code) ? $this->actionPool->get($code) : null;

        return (object) ($action instanceof ReturnsRecordsInterface
            ? array_map('strval', $action->getRecordFields())
            : []);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function decodeConfigForm(string $configFormJson): array
    {
        $decoded = json_decode($configFormJson, true);
        return is_array($decoded) ? array_map($this->createForms->addTo(...), $decoded) : [];
    }

    /**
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
                'note' => $this->triggerNotes->get($trigger->getEvent()),
            ] + (array) $this->triggerSettings->getForm($trigger->getEvent());
        }
        return $triggers;
    }
}

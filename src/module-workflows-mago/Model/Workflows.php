<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsMago\Model;

use Magento\Framework\AuthorizationInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface as Run;
use MagoAssistant\Mago\Api\Tool\ActionAclAwareToolInterface;
use MagoAssistant\Mago\Api\Tool\CategorisedToolInterface;
use MagoAssistant\Mago\Api\Tool\PresentableToolInterface;
use MagoAssistant\Mago\Api\Tool\UpfrontGuidanceToolInterface;
use MagoAssistant\Mago\Service\Privacy\PiiClass;

/**
 * The chat can point at a workflow or hand a request to the editor. It has no write or run path.
 */
class Workflows implements
    ActionAclAwareToolInterface,
    CategorisedToolInterface,
    PresentableToolInterface,
    UpfrontGuidanceToolInterface
{
    public const NAME = 'workflows';
    public const VIEW = 'MageOS_Workflows::view';
    public const MANAGE = 'MageOS_Workflows::manage';
    public const ASSISTANT = 'MagoAssistant_Mago::assistant_read';

    private const RUN_MODES = [Run::MODE_LIVE, Run::MODE_DRY_RUN, 'all'];

    /**
     * @param AuthorizationInterface $authorization
     * @param Catalog $catalog
     * @param DraftRequest $requests
     * @param Overview $overview
     * @param RunGuide $runGuide
     */
    public function __construct(
        private readonly AuthorizationInterface $authorization,
        private readonly Catalog $catalog,
        private readonly DraftRequest $requests,
        private readonly Overview $overview,
        private readonly RunGuide $runGuide
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getName(): string
    {
        return self::NAME;
    }

    /**
     * @inheritDoc
     */
    public function getDisplayName(): string
    {
        return (string) __('Workflows');
    }

    /**
     * @inheritDoc
     */
    public function getCategory(): string
    {
        return (string) __('Marketing');
    }

    /**
     * @inheritDoc
     */
    public function getStatusMessage(string $action, array $input): string
    {
        return (string) match ($action) {
            'templates' => __('Finding templates for this shop…'),
            'runs' => __('Checking recent workflow runs…'),
            'explain_run' => __('Checking the run and its progress…'),
            'explain' => __('Reading the workflow versions…'),
            'draft' => __('Preparing your request for the editor…'),
            default => __('Finding workflows…'),
        };
    }

    /**
     * @inheritDoc
     */
    public function getDescription(): string
    {
        return 'Find and explain store workflows, check recent runs, explain one run, find templates or prepare a '
            . 'workflow in the visual editor. For requests to automate something use draft, even without a template. '
            . 'Never saves, activates or runs anything.';
    }

    /**
     * @inheritDoc
     */
    public function getUpfrontGuidance(): string
    {
        return 'To create a new automation for future events (including putting orders on hold), use workflows draft '
            . 'alone. Do not fetch records or change shop settings. Pass only the requested business rules, in '
            . 'the merchant’s own words. Do not invent status codes, prices, currencies or extra actions.';
    }

    /**
     * @inheritDoc
     */
    public function getInstructions(): string
    {
        return 'Answer in the merchant’s language. For find, templates and runs use the workflowResults widget, '
            . 'one row per requested match. Copy each matching admin_url once as href. Omit missing links. '
            . 'Use the workflow name, template title or "Run #N" as title. For runs put the workflow name, '
            . 'status and started_local in detail. Label dry runs as tests. Default to live runs. '
            . 'Apply the requested period and report the returned dates. '
            . 'Do not claim a time filter without a returned period. Copy more when true. '
            . 'Do not guess why a run failed. A skipped run is not a failure. '
            . 'For a specific run number use explain_run with run_id alone, even for a test. '
            . 'When progress is present show workflowRun in a ```mago fenced block, including for unavailable runs. '
            . 'Copy the exact progress, guidance and admin_url tokens. Never output bare JSON. '
            . 'Only the merchant sees these details. Do not guess missing information or repeat actions. '
            . 'For what a workflow does, use explain with its ID. Find by name first if needed. '
            . 'For explain show workflowOverview with the exact returned tokens. Copy only fields that exist. '
            . 'A draft is not live. An off workflow does not start, even with a published version. '
            . 'Never infer steps or amounts from a name. '
            . 'For a change use workflow_id from find, asking which workflow if unclear. '
            . 'For draft with expires_in_minutes, show workflowRequest with the requested rule and exact admin_url '
            . 'as href, then explain next_step. Otherwise link to the suggested alternative if provided. '
            . 'Nothing is saved or activated in chat. Never submit forms.';
    }

    /**
     * @inheritDoc
     */
    public function isReadOnly(): bool
    {
        return true;
    }

    /**
     * @inheritDoc
     */
    public function isReadOnlyAction(array $input): bool
    {
        return true;
    }

    /**
     * @inheritDoc
     */
    public function getMagentoAcl(array $input = []): string
    {
        return self::VIEW;
    }

    /**
     * @inheritDoc
     */
    public function getActionAcl(array $input): ?string
    {
        return in_array($input['action'] ?? null, ['find', 'runs', 'explain', 'explain_run'], true) ? null : self::MANAGE;
    }

    /**
     * @inheritDoc
     */
    public function getParameterSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'action' => [
                    'type' => 'string',
                    'enum' => ['find', 'explain', 'runs', 'explain_run', 'templates', 'draft'],
                    'description' => 'find existing workflows, explain what a workflow does, runs for recent '
                        . 'activity, explain_run for one run and next steps, templates for ideas, draft to create or edit.',
                ],
                'query' => [
                    'type' => 'string',
                    'description' => 'For find or runs, part of a workflow name. For templates, a few search words.',
                    'maxLength' => 100,
                ],
                'state' => [
                    'type' => 'string',
                    'enum' => [...array_keys(Catalog::STATES), 'draft'],
                    'description' => 'Only for find. Draft means unpublished changes. Suspended means off after errors.',
                ],
                'workflow_id' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'description' => 'Required for explain. Optional for find, runs or draft. Omit for a new automation.',
                ],
                'run_id' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'description' => 'Required only for explain_run. The run number, never a workflow or order number.',
                ],
                'status' => [
                    'type' => 'string',
                    'enum' => RunGuide::STATES,
                    'description' => 'Optional filter for runs only. Omit for all statuses.',
                ],
                'mode' => [
                    'type' => 'string',
                    'enum' => self::RUN_MODES,
                    'description' => 'For runs. Defaults to live. Use dry_run for tests or all for both.',
                ],
                'period' => [
                    'type' => 'string',
                    'enum' => RunPeriod::OPTIONS,
                    'description' => 'For runs only. Calendar days in the store time zone. Weeks start on Monday. '
                        . 'Use last_7_days for the past seven days, last_week for the previous calendar week.',
                ],
                'request' => [
                    'type' => 'string',
                    'description' => 'For draft only. A complete instruction in the merchant’s language, including '
                        . 'their conditions. No credentials, personal data or invented recipients.',
                    'maxLength' => DraftRequest::MAX_LENGTH,
                ],
            ],
            'required' => ['action'],
            'additionalProperties' => false,
        ];
    }

    /**
     * @inheritDoc
     */
    public function getFieldClassification(string $action = ''): array
    {
        // Never send a merchant's workflow names or backend URLs to the model. The panel resolves the tokens.
        return [
            'admin_url' => [PiiClass::TOKENISE, 'url'],
            'name' => [PiiClass::TOKENISE, 'name'],
            'workflow_id' => [PiiClass::PUBLIC],
            'state' => [PiiClass::PUBLIC],
            'has_draft' => [PiiClass::PUBLIC],
            'version' => [PiiClass::PUBLIC],
            'published_summary' => [PiiClass::TOKENISE, 'published'],
            'draft_summary' => [PiiClass::TOKENISE, 'draft'],
            'start' => [PiiClass::PUBLIC],
            'run_id' => [PiiClass::PUBLIC],
            'progress' => [PiiClass::TOKENISE, 'progress'],
            'guidance' => [PiiClass::TOKENISE, 'guidance'],
            'status' => [PiiClass::PUBLIC],
            'mode' => [PiiClass::PUBLIC],
            'started_local' => [PiiClass::PUBLIC],
            'period' => [PiiClass::PUBLIC],
            'more' => [PiiClass::PUBLIC],
            // From installed packages, never from a saved workflow or an order.
            'template' => [PiiClass::PUBLIC],
            'description' => [PiiClass::PUBLIC],
            'expires_in_minutes' => [PiiClass::PUBLIC],
            'new_workflow' => [PiiClass::PUBLIC],
            'next_step' => [PiiClass::PUBLIC],
        ];
    }

    /**
     * @inheritDoc
     */
    public function execute(array $params): array
    {
        $extra = $this->getActionAcl($params);
        if (!$this->authorization->isAllowed(self::VIEW)
            || ($extra !== null && !$this->authorization->isAllowed($extra))
        ) {
            return ['error' => 'You do not have permission for this workflow action.'];
        }
        if (($params['action'] ?? null) === 'explain_run') {
            $number = $params['run_id'] ?? null;
            $runId = filter_var($number, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($runId === false || (!is_string($number) && !is_int($number)) || isset($params['workflow_id'])) {
                return ['error' => 'Use the run number from history as run_id. Omit workflow_id.'];
            }
            return $this->runGuide->explain($runId);
        }
        if (isset($params['run_id'])) {
            return ['error' => 'Use run_id only with explain_run.'];
        }
        $id = null;
        if (isset($params['workflow_id'])) {
            $id = filter_var($params['workflow_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($id === false || (!is_string($params['workflow_id']) && !is_int($params['workflow_id']))) {
                return ['error' => 'Use an existing workflow ID.'];
            }
        }
        $query = is_string($params['query'] ?? null) ? mb_substr(trim($params['query']), 0, 100) : '';
        $state = $params['state'] ?? null;
        if ($state !== null && (!is_string($state) || ($params['action'] ?? null) !== 'find')) {
            return ['error' => 'Use state only when finding workflows. Use status for runs.'];
        }
        $status = $params['status'] ?? null;
        $period = $params['period'] ?? null;
        $mode = $params['mode'] ?? Run::MODE_LIVE;
        if (!in_array($mode, self::RUN_MODES, true)) {
            return ['error' => 'Unknown run mode.'];
        }
        if ($period !== null && !in_array($period, RunPeriod::OPTIONS, true)) {
            return ['error' => 'Unknown run period.'];
        }
        return match ($params['action'] ?? null) {
            'find' => $this->catalog->find($id, $query, $state),
            'explain' => $id === null
                ? ['error' => 'Find the workflow first and supply its workflow_id.']
                : $this->overview->explain($id),
            'runs' => $status === null || in_array($status, RunGuide::STATES, true)
                ? $this->catalog->runs($id, $status, $period, $mode, $query)
                : ['error' => 'Unknown run status.'],
            'templates' => $this->catalog->templates($query),
            'draft' => $this->requests->prepare(
                is_string($params['request'] ?? null) ? trim($params['request']) : '',
                $id,
                (int) ($params['_admin_user_id'] ?? 0)
            ),
            default => ['error' => 'Unknown workflow action.'],
        };
    }
}

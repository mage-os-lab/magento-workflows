<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Model\Execution;

use Magento\Framework\Phrase;
use MageOS\Workflows\Api\ActionMetadataInterface;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\ConfigFieldTypesInterface;
use MageOS\Workflows\Api\ConfiguredListsInterface;
use MageOS\Workflows\Api\ConfiguredOutputInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ReturnsRecordsInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Definition\StepNames;
use MageOS\Workflows\Model\DryRun\TraceStep;
use MageOS\Workflows\Model\DryRun\TraceStepStatus;
use MageOS\Workflows\Model\Variable\ReadableConfig;
use MageOS\Workflows\Model\Variable\SecretsProviderInterface;
use MageOS\Workflows\Model\Webapi\StepDetailRedactor;

/**
 * Puts the steps of a run into words for its page.
 */
class StepDescriber
{
    /** Results that say little: how many emails left, and the state behind the status of an order */
    private const DETAILS = ['sent', 'state'];

    /**
     * @var array<string, string>|null
     */
    private ?array $secrets = null;

    /**
     * @var array<string, array<int, array<string, mixed>>> action code => fields, a list of runs asks often
     */
    private array $forms = [];

    public function __construct(
        private readonly ActionPool $actionPool,
        private readonly StepDetailRedactor $redactor,
        private readonly SecretsProviderInterface $secretsProvider,
        private readonly ValueFormatter $formatter,
        private readonly StepNames $stepNames
    ) {
    }

    /**
     * @param array<string, mixed> $row row of mageos_workflow_execution_step
     * @param array<string, mixed> $step step from the definition the run used, empty if unknown
     * @param string $recordType what the run is for, such as "sales_order"
     * @return array{
     *     nothing_to_do: bool,
     *     title: string,
     *     note: string,
     *     input: array<string, string>,
     *     output: array<string, string>,
     *     more: array<string, string>,
     *     checks: array<int, array{title: string, checks: array<int, array<string, mixed>>}>,
     *     error: string
     * }
     */
    public function describe(array $row, array $step, string $recordType = '', int $storeId = 0): array
    {
        $type = (string) ($step['type'] ?? '');
        $action = $this->getAction($step);
        $result = $this->decode($row['result'] ?? null);
        $output = $type === Definition::STEP_ACTION && is_array($result['output'] ?? null) ? $result['output'] : [];
        if ($action instanceof ReturnsRecordsInterface && is_array($output['items'] ?? null)) {
            $output['items'] = $this->formatter->formatRecords($output['items'], $storeId);
            if ($output['items'] !== '') {
                unset($output['count']); // the list says it
            }
        }
        $simulated = !empty($output['simulated']);
        $nothingToDo = $type === Definition::STEP_ACTION
            && ($result['status'] ?? '') === ActionResultInterface::STATUS_SKIPPED;
        [$input, $usual] = $this->describeInput(
            $this->visibleInput($step, $this->decode($row['input'] ?? null)),
            $action
        );
        // An answer that isn't JSON says nothing here
        $output = array_filter($output, static fn (mixed $value): bool => $value !== ['parse_error' => true]);
        $output = array_diff_key($output, ['simulated' => 1, 'note' => 1] + ($nothingToDo ? ['reason' => 1] : []));
        // "Status code. 200 is fine, 0 means no answer"
        $labels = array_map(
            static fn (string $label): string => explode('. ', $label)[0],
            match (true) {
                $action instanceof ConfiguredOutputInterface => $action->getConfiguredOutputFields(
                    (array) ($step['config'] ?? [])
                ),
                $action instanceof DescribesOutputInterface => $action->getOutputFields(),
                default => [],
            }
        );
        $fields = array_column($action === null ? [] : $this->getForm($action), null, 'name');
        $declared = $action instanceof ConfiguredListsInterface;
        $format = function (mixed $value, string $name) use ($fields, $recordType, $output, $storeId, $declared): string {
            // A user-named field such as "amount" has no implied currency or shop-specific meaning.
            if ($declared) {
                return $this->formatter->formatDeclared($value);
            }
            // "Disabled" for the status and the previous status, the same word as in the form of the step
            $field = $fields[(string) preg_replace('/^previous_/', '', $name)] ?? [];
            $isChoice = is_string($value) && in_array($value, array_column($field['options'] ?? [], 'value'), true);
            return $isChoice
                ? $this->formatter->format($value, $field)
                : $this->formatter->formatResult($value, $name, $recordType, $output, $storeId);
        };
        $details = array_filter(
            $output,
            static fn (int|string $name): bool => (!$declared && in_array($name, self::DETAILS, true))
                || ($labels !== [] && !isset($labels[$name])),
            ARRAY_FILTER_USE_KEY
        );
        $results = $this->label(array_diff_key($output, $details), $labels, $format);
        // An email returns its recipient and subject, which are among the settings already
        $repeated = array_intersect($results, $input);

        return [
            'nothing_to_do' => $nothingToDo,
            'title' => $step === [] ? (string) $row['step_key'] : $this->stepNames->getName($step),
            'note' => match (true) {
                $simulated => (string) __('Trial run: nothing was changed or sent.'),
                $nothingToDo => (string) ($result['output']['reason'] ?? ''),
                default => $this->getNote($type, $step, $result, (string) $row['status']),
            },
            'input' => $input,
            'output' => array_diff_key($results, $repeated),
            'more' => $usual + $repeated + $this->label($details, $labels, $format),
            'checks' => $this->getChecks($type, $step, $result),
            'error' => $this->redact((string) ($row['error'] ?? '')),
        ];
    }

    /**
     * Settings and results of a step in a test, with the words of the page of a run
     *
     * @param array<string, mixed> $step step from the definition
     * @return array{input: array<string, string>, output: array<string, string>} label => value
     */
    public function describeTest(TraceStep $traceStep, array $step): array
    {
        if ($traceStep->getType() !== Definition::STEP_ACTION) {
            return ['input' => [], 'output' => []]; // its sentence says it all
        }
        $described = $this->describe(
            [
                'step_key' => $traceStep->getStepKey(),
                'status' => $traceStep->getStatus()->value,
                'input' => (string) json_encode($traceStep->getConfig()),
                'result' => (string) json_encode([
                    'status' => $traceStep->getStatus() === TraceStepStatus::SKIPPED
                        ? ActionResultInterface::STATUS_SKIPPED
                        : ActionResultInterface::STATUS_SUCCESS,
                    'output' => $traceStep->getOutput(),
                ]),
            ],
            $step
        );
        return [
            'input' => $described['input'],
            // "[Invoice number]" stands for what only a real run knows, see Walker
            'output' => array_filter(
                $described['output'],
                static fn (string $value, string $label): bool => !str_starts_with($value, '[' . $label),
                ARRAY_FILTER_USE_BOTH
            ),
        ];
    }

    /**
     * @param array<string, mixed> $step
     * @param array<string, mixed> $result
     */
    private function getNote(string $type, array $step, array $result, string $status): string
    {
        if (isset($result['would'])) {
            return $this->redact((string) $result['would']); // a stored test
        }
        if ($type === Definition::STEP_DELAY && isset($result['from_version'], $result['to_version'])) {
            return (string) __(
                'Continued with version %1 after waiting on version %2.',
                (int) $result['to_version'],
                (int) $result['from_version']
            );
        }
        if ($type === Definition::STEP_BRANCH && isset($result['result'])) {
            return (string) ($result['result'] ? __('The conditions are met.') : __('The conditions are not met.'));
        }
        if ($type === Definition::STEP_SWITCH && $status === 'complete') {
            return (string) (isset($result['matched'])
                ? __('Took the path "%1".', StepNames::getPathName($step, (string) $result['matched']))
                : __('No path fit, so it went on with "Everything else".'));
        }
        if ($type === Definition::STEP_FOREACH && is_array($result['output'] ?? null)) {
            return $this->getLoopNote($result['output']);
        }
        return (string) match ($result['resolution'] ?? null) {
            'event' => __('It happened, so the workflow went on.'),
            'timeout' => $type === Definition::STEP_APPROVAL
                ? __('Nobody decided in time.')
                : __('It didn\'t happen in time.'),
            'approved' => $this->getDecisionNote(__('Approved by %1', $result['decided_by'] ?? __('someone')), $result),
            'rejected' => $this->getDecisionNote(__('Rejected by %1', $result['decided_by'] ?? __('someone')), $result),
            default => '',
        };
    }

    /**
     * @param array<string, mixed> $result
     */
    private function getDecisionNote(Phrase $decision, array $result): string
    {
        $note = trim((string) ($result['note'] ?? ''));

        return $decision . ($note === '' ? '.' : ': "' . $note . '"');
    }

    /**
     * @param array<string, mixed> $output
     */
    private function getLoopNote(array $output): string
    {
        $count = (int) ($output['count'] ?? 0);
        $failed = (int) ($output['failed'] ?? 0);
        $note = match (true) {
            $count === 0 => '',
            $failed === 0 => (string) ($count === 1 ? __('1 item, no errors.') : __('%1 items, no errors.', $count)),
            $failed === $count => (string) ($count === 1 ? __('1 item, it failed.') : __('%1 items, all failed.', $count)),
            default => (string) __('%1 of %2 items failed.', $failed, $count),
        };
        return trim($note . ' ' . ($output['message'] ?? ''));
    }

    /**
     * @param array<string, mixed> $step
     * @param array<string, mixed> $result
     * @return array<int, array{title: string, checks: array<int, array<string, mixed>>}>
     */
    private function getChecks(string $type, array $step, array $result): array
    {
        $checks = is_array($result['checks'] ?? null) ? $result['checks'] : [];
        if ($type !== Definition::STEP_SWITCH) {
            return $checks === [] ? [] : [['title' => '', 'checks' => $checks]];
        }
        $cases = [];
        foreach ($checks as $caseKey => $caseChecks) {
            $cases[] = ['title' => StepNames::getPathName($step, (string) $caseKey), 'checks' => (array) $caseChecks];
        }
        return $cases;
    }

    /**
     * @param array<string, mixed> $step
     */
    private function getAction(array $step): ?ActionMetadataInterface
    {
        $code = (string) ($step['action'] ?? '');

        $action = $code !== '' && $this->actionPool->has($code) ? $this->actionPool->get($code) : null;

        return $action instanceof ActionMetadataInterface ? $action : null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getForm(ActionMetadataInterface $action): array
    {
        return $this->forms[$action->getCode()] ??= $action->getConfigForm();
    }

    /**
     * Source text and field declarations belong to the editor. They are not inputs to display or echo back in tests.
     *
     * @param array<string, mixed> $step
     * @param array<int|string, mixed> $input
     * @return array<int|string, mixed>
     */
    public function visibleInput(array $step, array $input): array
    {
        $action = $this->getAction($step);
        if ($action instanceof ConfigFieldTypesInterface) {
            foreach ($action->getConfigFieldTypes() as $name => $type) {
                if ($type === ConfigFieldTypesInterface::LITERAL) {
                    unset($input[$name]);
                }
            }
        }
        return $input;
    }

    /**
     * What the user filled in, without conditions: they have a place of their own
     *
     * @param array<int|string, mixed> $input
     * @return array{array<string, string>, array<string, string>} label => value, first what the user decided, then
     *     choices that stayed as they come
     */
    private function describeInput(array $input, ?ActionMetadataInterface $action): array
    {
        $fields = array_column($action === null ? [] : $this->getForm($action), null, 'name');
        $labels = array_map(static fn (array $field): string => (string) $field['label'], $fields);
        $input = array_filter(
            ReadableConfig::from($action, $input),
            static fn (int|string $name): bool => ($fields[$name]['type'] ?? '') !== 'conditions',
            ARRAY_FILTER_USE_KEY
        );
        $usual = array_filter(
            $input,
            static fn (mixed $value, int|string $name): bool => ($fields[$name]['type'] ?? '') === 'select'
                && isset($fields[$name]['default']) && $value === $fields[$name]['default'],
            ARRAY_FILTER_USE_BOTH
        );
        $format = fn (mixed $value, string $name): string => $this->formatter->format($value, $fields[$name] ?? []);

        return [
            $this->label(array_diff_key($input, $usual), $labels, $format),
            $this->label($usual, $labels, $format),
        ];
    }

    /**
     * @param array<int|string, mixed> $values
     * @param array<string, string> $labels
     * @param callable(mixed, string): string $format gets a value and its name
     * @return array<string, string> label => value, without empty values
     */
    private function label(array $values, array $labels, callable $format): array
    {
        $labelled = [];
        foreach ($values as $name => $value) {
            $text = $value === null || $value === '' ? '' : $format($value, (string) $name);
            if ($text !== '') {
                $label = (string) ($labels[$name] ?? ucfirst(str_replace('_', ' ', (string) $name)));
                $labelled[$label] = $text;
            }
        }
        return $labelled;
    }

    /**
     * @return array<int|string, mixed>
     */
    private function decode(?string $json): array
    {
        $decoded = json_decode($this->redact((string) $json), true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * What an item of a loop is called, like "#000000012"
     */
    public function getItemName(mixed $item): string
    {
        return $this->redact($this->formatter->getName($item));
    }

    /**
     * Mask known secrets and whatever looks like a password or token.
     */
    public function redact(string $text): string
    {
        if ($text === '') {
            return '';
        }
        if ($this->secrets === null) {
            $this->secrets = [];
            foreach ($this->secretsProvider->listKeys() as $name) {
                $this->secrets[$name] = (string) $this->secretsProvider->get($name);
            }
        }
        return (string) $this->redactor->redact($text, $this->secrets);
    }
}

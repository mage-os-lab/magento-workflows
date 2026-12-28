<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Definition;

/**
 * The steps of a workflow, parsed and checked (docs/04-definition-format.md).
 *
 * Older schema versions only had fewer kinds of steps, so they are read like the current one and
 * become it with the next save.
 *
 * "ui" is what the editor remembers, such as positions. The engine only passes it on.
 */
class Definition
{
    public const SCHEMA_VERSION = 5;

    /**
     * Legacy version numbers accepted as input; all normalize to
     * SCHEMA_VERSION on parse.
     */
    public const SCHEMA_VERSIONS = [1, 2, 3, 4, 5];

    public const STEP_ACTION = 'action';
    public const STEP_DELAY = 'delay';
    public const STEP_BRANCH = 'branch';
    public const STEP_STOP = 'stop';
    public const STEP_WAIT = 'wait';
    public const STEP_SWITCH = 'switch';
    public const STEP_APPROVAL = 'approval';
    public const STEP_FOREACH = 'foreach';

    public const STEP_TYPES = [
        self::STEP_ACTION,
        self::STEP_DELAY,
        self::STEP_BRANCH,
        self::STEP_STOP,
        self::STEP_WAIT,
        self::STEP_SWITCH,
        self::STEP_APPROVAL,
        self::STEP_FOREACH,
    ];

    /**
     * A loop cannot park a run. LoopCheck also enforces a maximum depth of two.
     */
    public const LOOP_STEP_TYPES = [
        self::STEP_ACTION, self::STEP_BRANCH, self::STEP_SWITCH, self::STEP_STOP, self::STEP_FOREACH,
    ];

    /** @var array<string, string[]>|null computed once for the immutable graph */
    private ?array $loopsByStep = null;

    /** @var array<string|int, array<string|int, true>>|null */
    private ?array $expiredByStep = null;

    private const MAX_LABEL_LENGTH = 100;

    public const EDGE_FIELDS = [
        'next', 'body', 'on_true', 'on_false', 'on_event', 'on_timeout', 'on_approved', 'on_rejected',
    ];

    /**
     * @param array<string, array<int|string, mixed>> $steps step_key => step node
     * @param array<string, mixed>|null $ui non-semantic canvas layout block, preserved verbatim
     * @param array<string, mixed> $triggerConfig own values for the settings of the start, see TriggerSettings
     */
    private function __construct(
        private readonly array $steps,
        private readonly ?string $entry,
        private readonly ?array $ui = null,
        private readonly array $triggerConfig = []
    ) {
    }

    /**
     * @throws \InvalidArgumentException on malformed definitions
     */
    public static function fromJson(string $json): self
    {
        try {
            $data = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \InvalidArgumentException('Definition is not valid JSON: ' . $e->getMessage(), 0, $e);
        }
        return self::fromArray(is_array($data) ? $data : []);
    }

    /**
     * @param array<string, mixed> $data
     * @throws \InvalidArgumentException on malformed definitions
     */
    public static function fromArray(array $data): self
    {
        $schema = $data['schema'] ?? null;
        if (!in_array($schema, self::SCHEMA_VERSIONS, true)) {
            throw new \InvalidArgumentException(
                sprintf('Unsupported definition schema "%s"', is_scalar($schema) ? $schema : gettype($schema))
            );
        }
        // Legacy numbers (1-4) normalize upward here; the parsed document is
        // always current-schema. Serialization emits SCHEMA_VERSION, so stored
        // legacy documents upgrade on their next save.
        $steps = self::keepOldWaits($data)['steps'] ?? [];
        if (!is_array($steps)) {
            throw new \InvalidArgumentException('Definition "steps" must be an object');
        }
        foreach ($steps as $key => $step) {
            if (!is_string($key) || !preg_match('/^[a-zA-Z0-9_\-]{1,64}$/', $key)) {
                throw new \InvalidArgumentException(sprintf('Invalid step key "%s"', (string) $key));
            }
            $type = is_array($step) ? $step['type'] ?? null : null;
            if (!in_array($type, self::STEP_TYPES, true)) {
                throw new \InvalidArgumentException(
                    sprintf('Step "%s" has invalid type "%s"', $key, is_scalar($type) ? $type : gettype($type))
                );
            }
            foreach (self::EDGE_FIELDS as $edge) {
                $target = $step[$edge] ?? null;
                if ($target !== null && (!is_scalar($target) || !isset($steps[$target]))) {
                    throw new \InvalidArgumentException(
                        sprintf(
                            'Step "%s" edge "%s" points to unknown step "%s"',
                            $key,
                            $edge,
                            is_scalar($target) ? $target : gettype($target)
                        )
                    );
                }
            }
            if ($type === self::STEP_ACTION && !is_string($step['action'] ?? null)) {
                throw new \InvalidArgumentException(sprintf('Action step "%s" is missing "action"', $key));
            }
            if ($type === self::STEP_DELAY) {
                self::assertDuration($step['config']['duration'] ?? null, $key, 'config.duration');
                self::assertDelayExtras($step, $key);
            }
            if ($type === self::STEP_WAIT) {
                $event = $step['config']['event'] ?? null;
                if (!is_string($event) || $event === '' || !preg_match('/^[a-z0-9_.\-]{1,128}$/', $event)) {
                    throw new \InvalidArgumentException(
                        sprintf('Wait step "%s" is missing a valid config.event', $key)
                    );
                }
                self::assertDuration($step['config']['timeout'] ?? null, $key, 'config.timeout');
            }
            if ($type === self::STEP_SWITCH) {
                self::assertSwitchStep($step, $steps, $key);
            }
            if ($type === self::STEP_APPROVAL) {
                self::assertApprovalStep($step, $key);
            }
            if ($type === self::STEP_FOREACH && is_array($step['config'] ?? null)
                && array_key_exists('stop_on_overflow', $step['config']) && !is_bool($step['config']['stop_on_overflow'])
            ) {
                throw new \InvalidArgumentException(sprintf('Loop step "%s" "stop_on_overflow" must be a boolean', $key));
            }
            // Which list makes sense is LoopCheck's concern: a draft may not have one yet
            if ($type === self::STEP_FOREACH && isset($step['list']) && !is_string($step['list'])) {
                throw new \InvalidArgumentException(sprintf('Loop step "%s" "list" must be a string', $key));
            }
        }
        $entry = $data['entry'] ?? null;
        if ($entry !== null && (!is_scalar($entry) || !isset($steps[$entry]))) {
            throw new \InvalidArgumentException(
                sprintf('Entry step "%s" does not exist', is_scalar($entry) ? $entry : gettype($entry))
            );
        }
        if ($entry === null && $steps !== []) {
            throw new \InvalidArgumentException('Definition with steps must declare "entry"');
        }
        $ui = $data['ui'] ?? null;
        if ($ui !== null && !is_array($ui)) {
            throw new \InvalidArgumentException('Definition "ui" must be an object when present');
        }
        $triggerConfig = $data['trigger_config'] ?? [];
        if (!is_array($triggerConfig) || ($triggerConfig !== [] && array_is_list($triggerConfig))) {
            throw new \InvalidArgumentException('Definition "trigger_config" must be an object when present');
        }
        return new self($steps, $entry, $ui, $triggerConfig);
    }

    /**
     * "Wait 3 days, then continue at 9" used to let three full days pass and
     * then go on the next time it was 9. Since schema 5 it is the third day at 9.
     * Workflows from before keep their meaning.
     *
     * @param array<string, mixed> $data definition of any schema
     * @return array<string, mixed>
     */
    public static function keepOldWaits(array $data): array
    {
        if (!in_array($data['schema'] ?? null, [1, 2, 3, 4], true) || !is_array($data['steps'] ?? null)) {
            return $data;
        }
        foreach ($data['steps'] as $key => $step) {
            $config = is_array($step) && ($step['type'] ?? null) === self::STEP_DELAY ? $step['config'] ?? null : null;
            // With hours in it, a wait means the same as before
            if (isset($config['at']) && !str_contains((string) ($config['duration'] ?? ''), 'T')) {
                $data['steps'][$key]['config']['full_days'] = true;
            }
        }
        return $data;
    }

    /**
     * Switch step: first-match-wins cases, each reusing the serialized
     * condition-tree format, plus a nullable "default" edge and one shared
     * step-level revalidate_entity flag.
     *
     * @param array<string, mixed> $step
     * @param array<string, array<int|string, mixed>> $steps all steps, for edge-target validation
     * @throws \InvalidArgumentException on invalid switch shape
     */
    private static function assertSwitchStep(array $step, array $steps, string $key): void
    {
        $cases = $step['cases'] ?? null;
        if (!is_array($cases) || $cases === [] || array_keys($cases) !== range(0, count($cases) - 1)) {
            throw new \InvalidArgumentException(
                sprintf('Switch step "%s" must declare a non-empty "cases" list', $key)
            );
        }
        $seenKeys = [];
        foreach ($cases as $index => $case) {
            if (!is_array($case)) {
                throw new \InvalidArgumentException(
                    sprintf('Switch step "%s" case #%d must be an object', $key, $index)
                );
            }
            $caseKey = $case['key'] ?? null;
            if (!is_string($caseKey) || !preg_match('/^[a-zA-Z0-9_\-]{1,64}$/', $caseKey)) {
                throw new \InvalidArgumentException(
                    sprintf('Switch step "%s" case #%d has an invalid "key"', $key, $index)
                );
            }
            if (isset($seenKeys[$caseKey])) {
                throw new \InvalidArgumentException(
                    sprintf('Switch step "%s" declares duplicate case key "%s"', $key, $caseKey)
                );
            }
            $seenKeys[$caseKey] = true;
            $label = $case['label'] ?? null;
            if ($label !== null && (!is_string($label) || mb_strlen($label) > self::MAX_LABEL_LENGTH)) {
                throw new \InvalidArgumentException(sprintf(
                    'Switch step "%s" case "%s" label must be a text of up to %d characters',
                    $key,
                    $caseKey,
                    self::MAX_LABEL_LENGTH
                ));
            }
            $conditions = $case['conditions_serialized'] ?? null;
            if ($conditions !== null && !is_string($conditions)) {
                throw new \InvalidArgumentException(
                    sprintf('Switch step "%s" case "%s" conditions_serialized must be a string', $key, $caseKey)
                );
            }
            $target = $case['next'] ?? null;
            if ($target !== null && (!is_scalar($target) || !isset($steps[$target]))) {
                throw new \InvalidArgumentException(sprintf(
                    'Switch step "%s" case "%s" points to unknown step "%s"',
                    $key,
                    $caseKey,
                    is_scalar($target) ? $target : gettype($target)
                ));
            }
        }
        $default = $step['default'] ?? null;
        if ($default !== null && (!is_scalar($default) || !isset($steps[$default]))) {
            throw new \InvalidArgumentException(sprintf(
                'Switch step "%s" default edge points to unknown step "%s"',
                $key,
                is_scalar($default) ? $default : gettype($default)
            ));
        }
        $revalidate = $step['revalidate_entity'] ?? null;
        if ($revalidate !== null && !is_bool($revalidate)) {
            throw new \InvalidArgumentException(
                sprintf('Switch step "%s" revalidate_entity must be boolean', $key)
            );
        }
    }

    /**
     * An approval needs a time limit, otherwise the run could wait forever. The keys of
     * payload_fields become names of values, so they have to be unique and simple.
     *
     * @param array<string, mixed> $step
     * @throws \InvalidArgumentException
     */
    private static function assertApprovalStep(array $step, string $key): void
    {
        $config = is_array($step['config'] ?? null) ? $step['config'] : [];

        $title = $config['title'] ?? null;
        if (!is_string($title) || $title === '') {
            throw new \InvalidArgumentException(
                sprintf('Approval step "%s" is missing a valid config.title', $key)
            );
        }
        $instructions = $config['instructions'] ?? null;
        if ($instructions !== null && !is_string($instructions)) {
            throw new \InvalidArgumentException(
                sprintf('Approval step "%s" config.instructions must be a string', $key)
            );
        }
        // Required: a gate must be able to resolve itself by the timeout clock.
        self::assertDuration($config['timeout'] ?? null, $key, 'config.timeout');

        foreach (['assignee_role', 'assignee_user'] as $field) {
            $assignee = $config[$field] ?? null;
            if ($assignee !== null && (!is_string($assignee) || $assignee === '')) {
                throw new \InvalidArgumentException(
                    sprintf('Approval step "%s" config.%s must be a non-empty string', $key, $field)
                );
            }
        }
        if (isset($config['assignee_role'], $config['assignee_user'])) {
            throw new \InvalidArgumentException(
                sprintf('Approval step "%s" config needs assignee_role or assignee_user, not both', $key)
            );
        }
        foreach (['allow_bulk', 'reject_needs_note'] as $field) {
            if (!is_bool($config[$field] ?? false)) {
                throw new \InvalidArgumentException(
                    sprintf('Approval step "%s" config.%s must be boolean', $key, $field)
                );
            }
        }
        if (isset($config['remind_every'])) {
            self::assertDuration($config['remind_every'], $key, 'config.remind_every');
        }

        $notifyEmails = $config['notify_emails'] ?? null;
        if ($notifyEmails !== null) {
            if (!is_array($notifyEmails) || $notifyEmails === []
                || array_keys($notifyEmails) !== range(0, count($notifyEmails) - 1)
            ) {
                throw new \InvalidArgumentException(
                    sprintf('Approval step "%s" config.notify_emails must be a non-empty list', $key)
                );
            }
            foreach ($notifyEmails as $index => $email) {
                if (!is_string($email) || $email === '') {
                    throw new \InvalidArgumentException(
                        sprintf('Approval step "%s" notify_emails #%d must be a non-empty string', $key, $index)
                    );
                }
            }
        }

        $payloadFields = $config['payload_fields'] ?? null;
        if ($payloadFields === null) {
            return;
        }
        if (!is_array($payloadFields) || $payloadFields === []
            || array_keys($payloadFields) !== range(0, count($payloadFields) - 1)
        ) {
            throw new \InvalidArgumentException(
                sprintf('Approval step "%s" config.payload_fields must be a non-empty list', $key)
            );
        }
        $seenKeys = [];
        foreach ($payloadFields as $index => $field) {
            if (!is_array($field)) {
                throw new \InvalidArgumentException(
                    sprintf('Approval step "%s" payload_fields #%d must be an object', $key, $index)
                );
            }
            $fieldKey = $field['key'] ?? null;
            if (!is_string($fieldKey) || !preg_match('/^[a-zA-Z0-9_]{1,64}$/', $fieldKey)) {
                throw new \InvalidArgumentException(
                    sprintf('Approval step "%s" payload_fields #%d has an invalid "key"', $key, $index)
                );
            }
            if (isset($seenKeys[$fieldKey])) {
                throw new \InvalidArgumentException(
                    sprintf('Approval step "%s" declares duplicate payload_fields key "%s"', $key, $fieldKey)
                );
            }
            $seenKeys[$fieldKey] = true;
            if (!is_string($field['label'] ?? null) || ($field['label'] ?? '') === '') {
                throw new \InvalidArgumentException(
                    sprintf('Approval step "%s" payload_fields "%s" is missing a "label"', $key, $fieldKey)
                );
            }
            if (!in_array($field['type'] ?? null, ['string', 'number', 'boolean'], true)) {
                throw new \InvalidArgumentException(sprintf(
                    'Approval step "%s" payload_fields "%s" type must be one of string|number|boolean',
                    $key,
                    $fieldKey
                ));
            }
            $required = $field['required'] ?? null;
            if ($required !== null && !is_bool($required)) {
                throw new \InvalidArgumentException(sprintf(
                    'Approval step "%s" payload_fields "%s" required must be boolean',
                    $key,
                    $fieldKey
                ));
            }
        }
    }

    /**
     * @throws \InvalidArgumentException when the value is not an ISO-8601 duration string
     */
    private static function assertDuration(mixed $duration, string $stepKey, string $field): void
    {
        if (!is_string($duration)) {
            throw new \InvalidArgumentException(sprintf('Step "%s" is missing %s', $stepKey, $field));
        }
        try {
            new \DateInterval($duration);
        } catch (\Exception $e) {
            throw new \InvalidArgumentException(
                sprintf('Step "%s" %s "%s" is not ISO-8601', $stepKey, $field, $duration),
                0,
                $e
            );
        }
    }

    /**
     * @param array<string, mixed> $step
     * @throws \InvalidArgumentException on invalid delay extras (business_days / at)
     */
    private static function assertDelayExtras(array $step, string $key): void
    {
        if (array_key_exists('follow_changes', $step['config']) && !is_bool($step['config']['follow_changes'])) {
            throw new \InvalidArgumentException(
                sprintf('Delay step "%s" config.follow_changes must be boolean', $key)
            );
        }
        $businessDays = $step['config']['business_days'] ?? null;
        $at = $step['config']['at'] ?? null;
        $fullDays = $step['config']['full_days'] ?? null;
        if ($fullDays !== null && !is_bool($fullDays)) {
            throw new \InvalidArgumentException(
                sprintf('Delay step "%s" config.full_days must be boolean', $key)
            );
        }
        if ($businessDays === null && $at === null) {
            return;
        }
        if ($businessDays !== null && !is_bool($businessDays)) {
            throw new \InvalidArgumentException(
                sprintf('Delay step "%s" config.business_days must be boolean', $key)
            );
        }
        if ($at !== null && (!is_string($at) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $at))) {
            throw new \InvalidArgumentException(
                sprintf('Delay step "%s" config.at must be "HH:MM" 24-hour time', $key)
            );
        }
    }

    public function getSchemaVersion(): int
    {
        return self::SCHEMA_VERSION;
    }

    public function getEntryKey(): ?string
    {
        return $this->entry;
    }

    public function hasStep(string $key): bool
    {
        return isset($this->steps[$key]);
    }

    /**
     * @return array<string, mixed>
     */
    public function getStep(string $key): array
    {
        if (!isset($this->steps[$key])) {
            throw new \InvalidArgumentException(sprintf('Unknown step "%s"', $key));
        }
        return $this->steps[$key];
    }

    /**
     * @return array<string, array<int|string, mixed>>
     */
    public function getSteps(): array
    {
        return $this->steps;
    }

    /**
     * Where a step can go on, by the name of the way. The only place that knows this.
     *
     *   action/delay => ['next' => …]
     *   branch       => ['on_true' => …, 'on_false' => …]
     *   wait         => ['on_event' => …, 'on_timeout' => …]
     *   switch       => ['case:<key>' => …, …, 'default' => …]
     *   approval     => ['on_approved' => …, 'on_rejected' => …, 'on_timeout' => …]
     *   foreach      => ['body' => …, 'next' => …]
     *   stop         => []
     *
     * @return array<string, ?string> name => key of the next step or null
     * @throws \InvalidArgumentException when there is no such step
     */
    public function getStepEdges(string $stepKey): array
    {
        $step = $this->getStep($stepKey);
        $edge = static fn (array $node, string $field): ?string =>
            isset($node[$field]) && $node[$field] !== null ? (string) $node[$field] : null;

        switch ($step['type'] ?? null) {
            case self::STEP_ACTION:
            case self::STEP_DELAY:
                return ['next' => $edge($step, 'next')];
            case self::STEP_BRANCH:
                return ['on_true' => $edge($step, 'on_true'), 'on_false' => $edge($step, 'on_false')];
            case self::STEP_WAIT:
                return ['on_event' => $edge($step, 'on_event'), 'on_timeout' => $edge($step, 'on_timeout')];
            case self::STEP_APPROVAL:
                return [
                    'on_approved' => $edge($step, 'on_approved'),
                    'on_rejected' => $edge($step, 'on_rejected'),
                    'on_timeout' => $edge($step, 'on_timeout'),
                ];
            case self::STEP_FOREACH:
                return ['body' => $edge($step, 'body'), 'next' => $edge($step, 'next')];
            case self::STEP_SWITCH:
                $edges = [];
                foreach ((array) ($step['cases'] ?? []) as $case) {
                    if (is_array($case) && isset($case['key'])) {
                        $edges['case:' . (string) $case['key']] = $edge($case, 'next');
                    }
                }
                $edges['default'] = $edge($step, 'default');
                return $edges;
            case self::STEP_STOP:
            default:
                return [];
        }
    }

    /**
     * Every step that runs once per item: whatever can be reached from the
     * loop's "body" edge.
     *
     * @return string[]
     */
    public function getLoopSteps(string $loopKey): array
    {
        $found = [];
        $queue = [$this->getStepEdges($loopKey)['body'] ?? null];
        while ($queue !== []) {
            $key = array_shift($queue);
            if ($key === null || $key === $loopKey || isset($found[$key])) {
                continue;
            }
            $found[$key] = true;
            array_push($queue, ...array_values($this->getStepEdges($key)));
        }
        return array_map('strval', array_keys($found));
    }

    /**
     * Results that may have crossed a wait on the way here.
     *
     * @return array<string|int, true>
     */
    public function getExpiredResults(string $stepKey): array
    {
        $this->expiredByStep ??= WaitResults::expiredByStep($this);
        return $this->expiredByStep[$stepKey] ?? [];
    }

    /**
     * Every step that may have run when this one starts, in the order they run
     *
     * @return string[]
     */
    public function getStepsBefore(string $stepKey): array
    {
        $before = [];
        do {
            $found = count($before);
            foreach (array_keys($this->steps) as $key) {
                $key = (string) $key;
                foreach ($this->getStepEdges($key) as $target) {
                    if ($key !== $stepKey && $target !== null && ($target === $stepKey || isset($before[$target]))) {
                        $before[$key] = true;
                    }
                }
            }
        } while (count($before) > $found);
        return array_values(array_filter($this->getRunOrder(), static fn (string $key): bool => isset($before[$key])));
    }

    /**
     * All steps, each one after those that lead to it
     *
     * @return string[]
     */
    public function getRunOrder(): array
    {
        $order = $seen = [];
        $visit = function (string $key) use (&$visit, &$order, &$seen): void {
            if (isset($seen[$key]) || !$this->hasStep($key)) {
                return;
            }
            $seen[$key] = true;
            foreach (array_reverse($this->getStepEdges($key)) as $target) {
                if ($target !== null) {
                    $visit($target);
                }
            }
            $order[] = $key;
        };
        foreach (array_reverse(array_keys($this->steps)) as $key) {
            $visit((string) $key);
        }
        return array_reverse($order);
    }

    /**
     * Outermost first, regardless of the order of steps in the saved document.
     *
     * @return string[]
     */
    public function getEnclosingLoops(string $stepKey): array
    {
        if ($this->loopsByStep === null) {
            $this->loopsByStep = [];
            $sizes = [];
            foreach ($this->steps as $key => $step) {
                if (($step['type'] ?? null) === self::STEP_FOREACH) {
                    $body = $this->getLoopSteps((string) $key);
                    foreach ($body as $inside) {
                        $sizes[$inside][$key] = count($body);
                    }
                }
            }
            foreach ($sizes as $inside => $parents) {
                arsort($parents);
                $this->loopsByStep[$inside] = array_map('strval', array_keys($parents));
            }
        }
        return $this->loopsByStep[$stepKey] ?? [];
    }

    /**
     * The innermost loop a step belongs to, or null
     */
    public function getLoopOf(string $stepKey): ?string
    {
        $loops = $this->getEnclosingLoops($stepKey);
        return $loops === [] ? null : $loops[array_key_last($loops)];
    }

    /**
     * Non-semantic canvas layout block; null when the document has none.
     * Never read by the engine — preserved for round-tripping only.
     *
     * @return array<string, mixed>|null
     */
    public function getUi(): ?array
    {
        return $this->ui;
    }

    /**
     * The name a merchant gave a step, '' when it has none
     */
    public function getStepTitle(string $stepKey): string
    {
        $title = $this->ui['nodes'][$stepKey]['title'] ?? '';

        return is_string($title) ? trim($title) : '';
    }

    /**
     * Action codes referenced anywhere in the graph (import validation, ACL re-authorization)
     *
     * @return string[]
     */
    public function getActionCodes(): array
    {
        $codes = [];
        foreach ($this->steps as $step) {
            if (($step['type'] ?? null) === self::STEP_ACTION) {
                $codes[] = (string) $step['action'];
            }
        }
        return array_values(array_unique($codes));
    }

    /**
     * Event names referenced by wait steps (subscription binding at save time)
     *
     * @return string[]
     */
    public function getWaitEvents(): array
    {
        $events = [];
        foreach ($this->steps as $step) {
            if (($step['type'] ?? null) === self::STEP_WAIT) {
                $events[] = (string) $step['config']['event'];
            }
        }
        return array_values(array_unique($events));
    }

    /**
     * Settings of what starts the workflow, for example after how many hours a cart counts as abandoned
     *
     * @return array<string, mixed>
     */
    public function getTriggerConfig(): array
    {
        return $this->triggerConfig;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $data = [
            'schema' => self::SCHEMA_VERSION,
            'steps' => $this->steps,
            'entry' => $this->entry,
        ];
        if ($this->triggerConfig !== []) {
            $data['trigger_config'] = $this->triggerConfig;
        }
        if ($this->ui !== null) {
            $data['ui'] = $this->ui;
        }
        return $data;
    }

    public function toJson(): string
    {
        return json_encode($this->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}

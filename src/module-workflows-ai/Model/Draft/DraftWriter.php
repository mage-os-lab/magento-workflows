<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAi\Model\Draft;

use MageOS\Workflows\Api\Data\ValidationMessageInterface;
use MageOS\Workflows\Model\Connection\ServiceException;
use MageOS\Workflows\Model\Lifecycle\WorkflowFields;
use MageOS\Workflows\Model\Lifecycle\WorkflowLifecycle;
use MageOS\Workflows\Model\Validation\Check\CompletenessCheck;
use MageOS\Workflows\Model\Validation\Check\ConnectionCheck;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\WorkflowsAi\Model\Provider;
use MageOS\WorkflowsAi\Model\Validation\ProviderCheck;
use Psr\Log\LoggerInterface;

/**
 * Builds or changes a workflow from the merchant's own words. The answer of
 * the AI passes the same checks as a workflow made by hand, with two chances
 * to correct it. Nothing is stored.
 */
class DraftWriter
{
    private const MAX_DESCRIPTION = 4000;
    private const MAX_CURRENT = 60000;
    private const MAX_ANSWER = 200000;
    private const MAX_TOKENS = 8000;
    private const CORRECTIONS = 2;
    private const SECONDS = 150;
    private const SECONDS_FOR_ONE = 15;
    private const SHOWN_PROBLEMS = 20;
    /** The merchant finishes these: a setting only a person knows, an account that isn't connected yet */
    private const OPEN = [
        CompletenessCheck::CODE_STEP_INCOMPLETE,
        ConnectionCheck::CODE_CONNECTION_MISSING,
        ProviderCheck::CODE_NO_PROVIDER,
    ];

    public function __construct(
        private readonly Provider $provider,
        private readonly Instructions $instructions,
        private readonly ShopCatalog $catalog,
        private readonly ConditionCompiler $conditions,
        private readonly DraftCompiler $compiler,
        private readonly WorkflowFields $fields,
        private readonly WorkflowLifecycle $lifecycle,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @param array<string, mixed>|null $posted the workflow to change, fields as in workflow/saveJson
     * @return array{workflow: array<string, mixed>, summary: string, open_points: string[],
     *     messages: ValidationMessageInterface[], trigger_suggestion?: array<string, mixed>, setup_notes?: string[]}
     * @throws DraftFailedException
     * @throws ServiceException
     */
    public function write(string $description, ?array $posted): array
    {
        $description = trim($description);
        if ($description === '') {
            throw new DraftFailedException(__('Describe what should happen.'));
        }
        if (mb_strlen($description) > self::MAX_DESCRIPTION) {
            throw new DraftFailedException(__('The description is too long. Describe one workflow at a time.'));
        }
        if ($posted === []) {
            throw new DraftFailedException(__('This workflow could not be read. Reload the page and try again.'));
        }
        $current = $posted === null
            ? null
            : new CurrentWorkflow($this->fields->normalize($posted), $this->catalog, $this->conditions);
        if ($current !== null && strlen((string) $current->fields['definition']) > self::MAX_CURRENT) {
            throw new DraftFailedException(__('This workflow is too large for the AI. Change it by hand.'));
        }

        $accepted = $current === null ? [] : $this->describeErrors($this->lifecycle->check($current->fields));
        $messages = [['role' => 'user', 'text' => $this->instructions->forRequest($description, $current)]];
        $end = time() + self::SECONDS;
        for ($round = 0; ; $round++) {
            $text = $this->provider->ask(
                $this->instructions->forSystem(),
                $messages,
                self::MAX_TOKENS,
                $end - time()
            );
            $problems = [];
            $openPoints = [];
            $findings = [];
            $answer = $this->decode($text);
            if ($answer === null) {
                $problems[] = 'The answer is not a JSON object.';
            } elseif (is_string($answer['impossible'] ?? null) && trim($answer['impossible']) !== '') {
                throw new DraftFailedException(__('%1', self::toPlainText($answer['impossible'], 600)));
            } else {
                $fields = $this->fields->normalize(
                    $this->compiler->compile($answer, $description, $current, $problems, $openPoints)
                );
                $findings = $problems === [] ? $this->lifecycle->check($fields) : [];
                array_push($problems, ...array_diff($this->describeErrors($findings), $accepted));
                if ($problems === []) {
                    $suggestion = $this->catalog->triggerSuggestion($fields, $answer['trigger_suggestion'] ?? null);
                    $summary = $this->catalog->triggerSummary($fields)
                        ?? self::toPlainText($answer['summary'] ?? '', 600);
                    if ($this->needsWebsite($fields['definition'])) {
                        $summary = (string) __(
                            'Choose a website in this shop. Publishing to an external marketplace requires a connector.'
                        );
                        if ($current === null && count($answer['steps']) === 1) {
                            $fields['name'] = (string) __('Set Product Websites');
                        }
                    }
                    return [
                        'workflow' => $fields,
                        ...($suggestion === null ? [] : ['trigger_suggestion' => $suggestion]),
                        'summary' => $summary,
                        ...$this->review($answer['open_points'] ?? [], $openPoints, $findings, $fields['definition']),
                        'messages' => $findings,
                    ];
                }
            }
            if ($round >= self::CORRECTIONS || $end - time() < self::SECONDS_FOR_ONE) {
                $this->logger->info('AI draft refused', ['problems' => $problems]);
                throw new DraftFailedException(__(
                    'The AI didn\'t find a workflow that works here. Describe it in other words, or start with one part '
                    . 'of it.'
                ));
            }
            $messages[] = ['role' => 'assistant', 'text' => $text];
            $messages[] = ['role' => 'user', 'text' => $this->instructions->forCorrection(
                array_slice(array_values(array_unique($problems)), 0, self::SHOWN_PROBLEMS)
            )];
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decode(string $text): ?array
    {
        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        if ($start === false || $end === false || strlen($text) > self::MAX_ANSWER) {
            return null;
        }
        $answer = json_decode(substr($text, $start, $end - $start + 1), true, 64);

        return is_array($answer) ? $answer : null;
    }

    /**
     * @param ValidationMessageInterface[] $messages
     * @return string[]
     */
    private function describeErrors(array $messages): array
    {
        $texts = [];
        foreach ($messages as $message) {
            if ($message->getSeverity() === ValidationMessageInterface::SEVERITY_ERROR
                && !in_array($message->getCode(), self::OPEN, true)
            ) {
                $step = $message->getStepKey();
                $texts[] = ($step === null ? '' : sprintf('Step "%s": ', $step)) . $message->getMessage();
            }
        }
        return $texts;
    }

    /**
     * An incomplete local listing is editable. Do not let a generated
     * description present it as a working sales channel integration.
     */
    private function needsWebsite(string $definition): bool
    {
        if (!str_contains($definition, 'product.assign_websites')) {
            return false;
        }
        foreach (json_decode($definition, true)['steps'] ?? [] as $step) {
            if (($step['action'] ?? '') === 'product.assign_websites' && empty($step['config']['website_ids'])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Keep explicit checks and compiler warnings actionable, even when the editor already asks for
     * missing settings. Free text from the provider can repeat those questions in any language.
     * Show it with the original suggestion so choosing a value completes the task.
     *
     * @param string[] $own
     * @param ValidationMessageInterface[] $findings
     * @return array{open_points: string[], setup_notes?: string[]}
     */
    private function review(mixed $given, array $own, array $findings, string $definition): array
    {
        $guided = false;
        $steps = null;
        foreach ($findings as $finding) {
            if (!$finding instanceof ValidationMessage || $finding->getCode() !== CompletenessCheck::CODE_STEP_INCOMPLETE) {
                continue;
            }
            $steps ??= json_decode($definition, true)['steps'] ?? [];
            $key = $finding->getStepKey();
            $action = $key !== null ? ($steps[$key]['action'] ?? '') : '';
            if (($finding->getField() === 'segment' && ($key === null || $action === 'data.customer_segment'))
                || ($finding->getField() === 'to' && $action === 'notify.email')
                || ($finding->getField() === 'website_ids' && $action === 'product.assign_websites')
            ) {
                $guided = true;
                break;
            }
        }
        $checks = [];
        $notes = [];
        foreach (is_array($given) ? array_slice($given, 0, 10) : [] as $point) {
            $explicit = is_array($point);
            $text = self::toPlainText($explicit ? ($point['check'] ?? '') : $point, 300);
            if ($text === '') {
                continue;
            }
            if ($guided && !$explicit) {
                $notes[] = $text;
            } else {
                $checks[] = $text;
            }
        }
        $checks = array_values(array_unique(array_merge($checks, $own)));
        $notes = array_values(array_diff(array_unique($notes), $checks));
        return ['open_points' => $checks] + ($notes ? ['setup_notes' => $notes] : []);
    }

    private static function toPlainText(mixed $text, int $length): string
    {
        return is_scalar($text) ? mb_substr(trim(strip_tags((string) $text)), 0, $length) : '';
    }
}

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
     *     messages: ValidationMessageInterface[], trigger_suggestion?: array<string, mixed>}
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
                    return [
                        'workflow' => $fields,
                        ...($suggestion === null ? [] : ['trigger_suggestion' => $suggestion]),
                        'summary' => self::toPlainText($answer['summary'] ?? '', 600),
                        'open_points' => $this->getOpenPoints($answer['open_points'] ?? [], $openPoints),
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
     * @param string[] $own
     * @return string[]
     */
    private function getOpenPoints(mixed $given, array $own): array
    {
        $points = array_map(
            static fn (mixed $point): string => self::toPlainText($point, 300),
            is_array($given) ? array_slice(array_values($given), 0, 10) : []
        );
        return array_values(array_unique(array_filter([...$points, ...$own])));
    }

    private static function toPlainText(mixed $text, int $length): string
    {
        return is_scalar($text) ? mb_substr(trim(strip_tags((string) $text)), 0, $length) : '';
    }
}

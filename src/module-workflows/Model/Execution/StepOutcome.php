<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Execution;

use MageOS\Workflows\Api\ReturnsRecordsInterface;
use MageOS\Workflows\Api\SummarizesResultInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Definition\StepNames;

/**
 * What a step did or found, in a few words. The same words for a run and for a test.
 */
class StepOutcome
{
    /** They only prepare something for the steps after them, and so does every "data." action */
    private const HELPERS = ['flow.calculate', 'flow.count', 'flow.set_variable', 'flow.sum'];

    private const TEXTS_SHOWN = 4;
    private const REASONS_SHOWN = 3;
    private const VALUE_LENGTH = 60;

    public function __construct(
        private readonly ActionPool $actionPool,
        private readonly StepNames $stepNames
    ) {
    }

    /**
     * Whether something has happened when this step is done. Looking something up, waiting and
     * checking conditions don't count.
     *
     * @param array<string, mixed> $step
     */
    public function isVisible(array $step): bool
    {
        $code = (string) ($step['action'] ?? '');

        return match ($step['type'] ?? null) {
            Definition::STEP_APPROVAL => true,
            Definition::STEP_ACTION => !in_array($code, self::HELPERS, true) && !str_starts_with($code, 'data.')
                && !($this->actionPool->has($code) && $this->actionPool->get($code) instanceof ReturnsRecordsInterface),
            default => false,
        };
    }

    /**
     * What a visible step did
     *
     * @param array<string, mixed>|null $result as stored with the run, null when it isn't known or not for everybody
     */
    public function describe(Definition $definition, string $stepKey, ?array $result, int $count = 1): string
    {
        $step = $definition->hasStep($stepKey) ? $definition->getStep($stepKey) : [];
        if ($count > 1) {
            return (string) __('%1 (%2 times)', $this->stepNames->getNameIn($definition, $stepKey), $count);
        }
        $text = '';
        if (($step['type'] ?? null) === Definition::STEP_APPROVAL) {
            $text = $this->describeDecision($result ?? []);
        } elseif (is_array($result['output'] ?? null) && $this->actionPool->has((string) ($step['action'] ?? ''))) {
            $action = $this->actionPool->get((string) $step['action']);
            // A test has names like "[Invoice number]" for what only a real run knows
            $known = array_filter(
                $result['output'],
                static fn (mixed $value): bool => !is_string($value) || !preg_match('/^\[.*\]$/', $value)
            );
            $text = $action instanceof SummarizesResultInterface ? $action->summarizeResult($known) : '';
        }
        return $text ?: $this->stepNames->getNameIn($definition, $stepKey);
    }

    /**
     * Why nothing came after this step: "Didn't match: Order Total is more than $300.00 (it was $287.00)"
     *
     * @param array<string, mixed> $result as stored with the run
     */
    public function describeEnd(Definition $definition, string $stepKey, array $result): string
    {
        $step = $definition->hasStep($stepKey) ? $definition->getStep($stepKey) : [];
        $checks = is_array($result['checks'] ?? null) ? $result['checks'] : [];

        return (string) match ($step['type'] ?? null) {
            Definition::STEP_BRANCH => match ($result['result'] ?? null) {
                true => __('No step comes after "%1", and it was met.', $this->stepNames->getNameIn($definition, $stepKey)),
                false => self::describeChecks($checks),
                default => '',
            },
            Definition::STEP_SWITCH => isset($result['matched'])
                ? __('No step comes after the path "%1".', StepNames::getPathName($step, (string) $result['matched']))
                : self::describeChecks(array_merge(...array_values(array_filter($checks, 'is_array')))),
            Definition::STEP_WAIT => match ($result['resolution'] ?? null) {
                'event' => __('What it waited for has happened.'),
                'timeout' => __('What it waited for didn\'t happen in time.'),
                default => '',
            },
            Definition::STEP_FOREACH => match ((int) ($result['output']['count'] ?? -1)) {
                -1 => '',
                0 => trim((string) ($result['output']['message'] ?? '')) ?: __('There were no items.'),
                1 => __('There was nothing to do for the item.'),
                default => __('There was nothing to do for any of the %1 items.', $result['output']['count']),
            },
            default => '',
        };
    }

    /**
     * The conditions that didn't match, with what was found
     *
     * @param array<int, array<string, mixed>> $checks see ConditionReport
     */
    public static function describeChecks(array $checks): string
    {
        $reasons = [];
        foreach ($checks as $check) {
            $isReason = is_array($check) && ($check['matched'] ?? null) === false && ($check['checked'] ?? true)
                && empty($check['group_matched']);
            if ($isReason && !empty($check['label'])) {
                $wanted = trim($check['label'] . ' ' . ($check['operator'] ?? '') . ' ' . ($check['expected'] ?? ''));
                $found = trim((string) ($check['actual'] ?? ''));
                $reasons[] = $found === ''
                    ? (string) __('%1 (it was empty)', $wanted)
                    : (string) __('%1 (it was %2)', $wanted, self::shorten($found, self::VALUE_LENGTH));
            }
        }
        return $reasons === []
            ? (string) __('The conditions didn\'t match.')
            : (string) __('Didn\'t match: %1', self::join(array_unique($reasons), '; ', self::REASONS_SHOWN));
    }

    /**
     * @param string[] $texts
     */
    public static function join(array $texts, string $separator = ', ', int $shown = self::TEXTS_SHOWN): string
    {
        $more = count($texts) - $shown;
        // "and 1 more" is no shorter
        if ($more > 1) {
            $texts = [...array_slice($texts, 0, $shown), (string) __('and %1 more', $more)];
        }
        return implode($separator, $texts);
    }

    public static function shorten(string $text, int $length): string
    {
        $text = trim($text);

        return mb_strlen($text) > $length ? rtrim(mb_substr($text, 0, $length)) . '…' : $text;
    }

    /**
     * @param array<string, mixed> $result
     */
    private function describeDecision(array $result): string
    {
        return (string) match ($result['resolution'] ?? null) {
            'approved' => __('Approved by %1', $result['decided_by'] ?? __('someone')),
            'rejected' => __('Rejected by %1', $result['decided_by'] ?? __('someone')),
            'timeout' => __('Nobody decided in time'),
            default => '',
        };
    }
}

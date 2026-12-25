<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\DryRun;

use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Definition\StepNames;
use MageOS\Workflows\Model\Execution\StepOutcome;

/**
 * The answer of a test in one sentence: what would happen, that nothing would, or where it would stop.
 * Uses the words of RunSummary, so a test promises what the run says later.
 */
class TraceSummary
{
    public const RUNS = 'runs';
    public const NOTHING = 'nothing';
    public const PROBLEM = 'problem';

    /** Steps every run gets to have this path, see PathExplorer */
    private const MAIN_PATH = 'p1';

    public function __construct(
        private readonly StepOutcome $stepOutcome,
        private readonly StepNames $stepNames
    ) {
    }

    /**
     * @return array{result: string, headline: string}
     */
    public function get(Trace $trace, string $definitionJson): array
    {
        if ($trace->hasErrors()) {
            return [
                'result' => self::PROBLEM,
                'headline' => (string) current($trace->getValidation())->getMessage(),
            ];
        }
        if ($trace->getObstacle() !== null) {
            return $this->nothing($trace->getObstacle() . ' ' . ($trace->getSteps() === []
                ? '' : __('The steps show what would happen otherwise.')));
        }
        if ($trace->isSkipped()) {
            return $this->nothing(StepOutcome::describeChecks($trace->getChecks()));
        }
        if ($trace->getSteps() === []) {
            return $this->nothing((string) __('There are no steps yet.'));
        }
        $definition = Definition::fromJson($definitionJson);

        return $this->getProblem($definition, $trace->getSteps()) ?? $this->describe($definition, $trace->getSteps());
    }

    /**
     * @param TraceStep[] $steps
     * @return array{result: string, headline: string}|null
     */
    private function getProblem(Definition $definition, array $steps): ?array
    {
        $failed = array_filter(
            $steps,
            static fn (TraceStep $step): bool => $step->getStatus() === TraceStepStatus::WOULD_FAIL
        );
        // One that every run gets to is worse
        usort($failed, static fn (TraceStep $a, TraceStep $b): int => self::isSure($b) <=> self::isSure($a));
        $first = $failed[0] ?? null;
        if ($first === null) {
            return null;
        }
        $name = $this->stepNames->getNameIn($definition, $first->getStepKey());
        $reason = $first->getError() ?? (string) $first->getWould();

        return ['result' => self::PROBLEM, 'headline' => (string) match (true) {
            $first->getIteration() !== null => __('For some items it would stop at %1: %2', $name, $reason),
            self::isSure($first) => __('It would stop at %1: %2', $name, $reason),
            default => __('On one of the paths it would stop at %1: %2', $name, $reason),
        }];
    }

    /**
     * @param TraceStep[] $steps
     * @return array{result: string, headline: string}
     */
    private function describe(Definition $definition, array $steps): array
    {
        $counts = $lastSteps = $done = $idle = [];
        $last = $fork = null;
        $goesOn = false;
        foreach ($steps as $step) {
            $key = $step->getStepKey();
            $isVisible = $this->stepOutcome->isVisible($definition->getStep($key))
                && $step->getStatus() !== TraceStepStatus::PRODUCTION_STOPS_HERE;
            if (!self::isSure($step)) {
                $goesOn = $goesOn || $isVisible && $step->getStatus() === TraceStepStatus::WOULD_RUN;
                continue;
            }
            if ($step->getIteration() === null) {
                $last = $step;
                $fork = $step->getEdgeTaken() === null && $step->getTiming() !== null ? $step : $fork;
            }
            if (!$isVisible) {
                continue;
            }
            if ($step->getStatus() === TraceStepStatus::WOULD_RUN) {
                $counts[$key] = ($counts[$key] ?? 0) + 1;
                $lastSteps[$key] = $step;
            } else {
                $idle[$key] = $this->stepNames->getNameIn($definition, $key)
                    . ': ' . ($step->getOutput()['reason'] ?? __('Nothing to do'));
            }
        }
        foreach ($lastSteps as $key => $step) {
            $done[] = $this->stepOutcome->describe($definition, $key, ['output' => $step->getOutput()], $counts[$key]);
        }
        if ($done === [] && !$goesOn) {
            return $this->nothing($idle !== [] ? implode('; ', $idle) : $this->describeEnd($definition, $last));
        }
        $texts = [];
        if ($done !== []) {
            $texts[] = __('This would happen: %1.', StepOutcome::join($done));
        }
        if ($idle !== []) {
            $texts[] = __('Nothing to do: %1.', implode('; ', $idle));
        }
        if ($goesOn && $fork !== null) {
            $name = $this->stepNames->getNameIn($definition, $fork->getStepKey());
            $texts[] = $done === []
                ? __('What happens depends on "%1".', $name)
                : __('What happens then depends on "%1".', $name);
        }
        // The subject of an email may have an end of its own, and "behind!." has one too many
        $headline = (string) preg_replace('/(?<=[.!?])\.(?=\s|$)/', '', implode(' ', $texts));

        return ['result' => self::RUNS, 'headline' => $headline];
    }

    private function describeEnd(Definition $definition, ?TraceStep $last): string
    {
        if ($last === null) {
            return '';
        }
        $found = $last->getOutput();
        $cases = array_column((array) ($found['cases'] ?? []), 'checks', 'key');

        return $this->stepOutcome->describeEnd(
            $definition,
            $last->getStepKey(),
            ['checks' => $found['checks'] ?? $cases, 'output' => $found] + $found
        );
    }

    /**
     * @return array{result: string, headline: string}
     */
    private function nothing(string $reason): array
    {
        return [
            'result' => self::NOTHING,
            'headline' => trim(__('Nothing would happen.') . ' ' . $reason),
        ];
    }

    private static function isSure(TraceStep $step): bool
    {
        return in_array(self::MAIN_PATH, $step->getPathIds(), true);
    }
}

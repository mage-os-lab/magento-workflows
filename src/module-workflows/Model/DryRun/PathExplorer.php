<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\DryRun;

/**
 * Which step the Walker looks at next. One path is followed to its end before the next one starts.
 *
 * Paths often meet again. A step they share is only tested once and knows all paths that lead to
 * it, so many waiting steps can't multiply the result. The limit counts steps, not paths.
 */
class PathExplorer
{
    public const DEFAULT_MAX_DISTINCT_STEPS = 200;

    /**
     * Pending frontier: each entry is [stepKey, pathId, pastProductionStop, time].
     *
     * @var array<int, array{0: string, 1: string, 2: bool, 3: ?\DateTimeImmutable}>
     */
    private array $stack = [];

    /**
     * step key => index into $steps (rejoin lookups + path-id merges)
     *
     * @var array<string, int>
     */
    private array $index = [];

    /** @var TraceStep[] */
    private array $steps = [];

    private int $pathCounter = 0;

    private string $pathPrefix = 'p';

    private bool $truncated = false;

    public function __construct(
        private readonly int $maxDistinctSteps = self::DEFAULT_MAX_DISTINCT_STEPS
    ) {
    }

    /**
     * @param Visit|null $loop walk the steps inside this loop: they start on its path
     */
    public function seed(string $entryKey, ?Visit $loop = null): void
    {
        if ($loop === null) {
            $this->stack[] = [$entryKey, $this->nextPathId(), false, null];
            return;
        }
        $this->pathPrefix = $loop->getPathId() . '.';
        $this->stack[] = [$entryKey, $loop->getPathId(), $loop->isPastProductionStop(), $loop->getTime()];
    }

    /**
     * Add the finished steps of a loop's items behind the loop itself
     *
     * @param TraceStep[] $steps
     */
    public function append(array $steps): void
    {
        array_push($this->steps, ...$steps);
    }

    /**
     * Next step to evaluate, or null when the frontier is drained or the cap is
     * hit. Steps already visited are silently merged (rejoin) and skipped.
     */
    public function next(): ?Visit
    {
        while ($this->stack !== []) {
            [$stepKey, $pathId, $pastStop, $time] = array_pop($this->stack);

            if (isset($this->index[$stepKey])) {
                // Rejoin: the shared tail is already rendered; just record that
                // this path also reaches it, and do not re-walk its subtree.
                $this->steps[$this->index[$stepKey]]->addPathId($pathId);
                continue;
            }

            // Item previews are appended to the trace. They do not consume the
            // slots for distinct steps such as the branch after the inner loop.
            if (count($this->index) >= $this->maxDistinctSteps) {
                $this->truncated = true;
                return null;
            }

            return new Visit($stepKey, $pathId, $pastStop, $time);
        }
        return null;
    }

    /**
     * Record the evaluated step and schedule the edges the walker chose to
     * follow. Non-null targets only; a single follow edge keeps the current
     * path id, a fan-out mints a fresh id per edge.
     *
     * @param array<int, array{label: string, target: ?string}> $followEdges
     * @param bool $productionStops true when production would terminate after
     *        this step, so everything downstream is dry-run-only
     */
    public function place(Visit $visit, TraceStep $step, array $followEdges, bool $productionStops): void
    {
        $step->addPathId($visit->getPathId());
        $this->index[$visit->getStepKey()] = count($this->steps);
        $this->steps[] = $step;

        $targets = array_values(array_filter(
            $followEdges,
            static fn (array $edge): bool => $edge['target'] !== null
        ));
        if ($targets === []) {
            return;
        }

        $pastStop = $visit->isPastProductionStop() || $productionStops;
        $fanOut = count($targets) > 1;
        $timing = $step->getTiming();
        $time = $timing === null
            ? $visit->getTime()
            : new \DateTimeImmutable($timing['resume_at'], new \DateTimeZone('UTC'));

        // Reverse so the first declared edge is popped (and thus rendered) first
        // under the LIFO stack — depth-first pre-order.
        foreach (array_reverse($targets) as $edge) {
            $pathId = $fanOut ? $this->nextPathId() : $visit->getPathId();
            $this->stack[] = [(string) $edge['target'], $pathId, $pastStop, $time];
        }
    }

    /**
     * @return TraceStep[]
     */
    public function getSteps(): array
    {
        return $this->steps;
    }

    public function isTruncated(): bool
    {
        return $this->truncated;
    }

    private function nextPathId(): string
    {
        return $this->pathPrefix . (++$this->pathCounter);
    }
}

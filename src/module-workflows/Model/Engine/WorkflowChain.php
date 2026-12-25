<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Engine;

/**
 * The workflows whose actions led to what happens right now, oldest first.
 *
 * Set while a run executes and handed on with every event it causes, so the
 * dispatcher sees when a workflow is about to start itself again. The root names
 * the first event of the chain, see ChainGuard.
 */
class WorkflowChain
{
    /**
     * @var int[]
     */
    private array $workflowIds = [];

    private ?string $root = null;

    /**
     * @return int[]
     */
    public function get(): array
    {
        return $this->workflowIds;
    }

    /**
     * What started it all, null outside of a chain
     */
    public function getRoot(): ?string
    {
        return $this->root;
    }

    /**
     * @param int[] $workflowIds
     */
    public function follow(array $workflowIds, callable $callback, ?string $root = null): void
    {
        $previous = [$this->workflowIds, $this->root];
        [$this->workflowIds, $this->root] = [array_map('intval', array_values($workflowIds)), $root];
        try {
            $callback();
        } finally {
            [$this->workflowIds, $this->root] = $previous;
        }
    }
}

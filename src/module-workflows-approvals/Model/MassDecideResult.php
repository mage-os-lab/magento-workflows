<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Model;

/**
 * What happened to the selected approvals
 */
class MassDecideResult
{
    private int $decided = 0;
    private int $skippedNotBulk = 0;
    private int $forSomebodyElse = 0;
    private int $withoutNote = 0;
    private int $alreadyDecided = 0;
    private int $failed = 0;

    public function addDecided(): void
    {
        $this->decided++;
    }

    public function addSkippedNotBulk(): void
    {
        $this->skippedNotBulk++;
    }

    public function addForSomebodyElse(): void
    {
        $this->forSomebodyElse++;
    }

    public function addWithoutNote(): void
    {
        $this->withoutNote++;
    }

    public function addAlreadyDecided(): void
    {
        $this->alreadyDecided++;
    }

    public function addFailed(): void
    {
        $this->failed++;
    }

    public function getDecided(): int
    {
        return $this->decided;
    }

    /**
     * How many are left without a decision
     */
    public function getLeftOut(): int
    {
        return $this->skippedNotBulk + $this->forSomebodyElse + $this->withoutNote + $this->failed;
    }

    /**
     * The message above the list, with everything that was left out and why
     *
     * @param string $decision 'approved' | 'rejected'
     */
    public function toMessage(string $decision): string
    {
        $count = $this->decided;
        $parts = [match (true) {
            $count === 0 => __('Nothing was decided.'),
            $decision === 'approved' => $count === 1 ? __('1 request approved.') : __('%1 requests approved.', $count),
            default => $count === 1 ? __('1 request rejected.') : __('%1 requests rejected.', $count),
        }];
        if ($this->skippedNotBulk > 0) {
            $parts[] = __('Left out, open them one by one: %1.', $this->skippedNotBulk);
        }
        if ($this->withoutNote > 0) {
            $parts[] = __('Left out, a rejection needs a note there: %1.', $this->withoutNote);
        }
        if ($this->forSomebodyElse > 0) {
            $parts[] = __('Left out, somebody else has to decide: %1.', $this->forSomebodyElse);
        }
        if ($this->alreadyDecided > 0) {
            $parts[] = __('Decided already or no longer needed: %1.', $this->alreadyDecided);
        }
        if ($this->failed > 0) {
            $parts[] = __('Not saved because of an error, please try again: %1.', $this->failed);
        }
        return implode(' ', $parts);
    }
}

<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Trigger;

use MageOS\Workflows\Api\EventRecorderInterface;
use MageOS\Workflows\Api\TriggerSourceInterface;

/**
 * workflow_triggers.xml only describes triggers. Whether one can ever fire
 * depends on the installed modules, so the sources that deliver events answer.
 */
class TriggerAvailability
{
    /**
     * @param TriggerSourceInterface[] $sources
     * @param bool $runsSchedules set by the package that starts workflows on a schedule
     */
    public function __construct(
        private readonly array $sources = [],
        private readonly bool $runsSchedules = false,
        private readonly ?EventRecorderInterface $recorder = null
    ) {
    }

    public function getRecorder(): ?EventRecorderInterface
    {
        return $this->recorder;
    }

    /**
     * Can a schedule start a workflow in this shop?
     */
    public function runsSchedules(): bool
    {
        return $this->runsSchedules;
    }

    /**
     * Can the event start a workflow in this shop?
     */
    public function isAvailable(string $event): bool
    {
        foreach ($this->sources as $source) {
            if ($source->canFire($event)) {
                return true;
            }
        }
        return false;
    }
}

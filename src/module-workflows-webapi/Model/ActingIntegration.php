<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsWebapi\Model;

/**
 * Remembers whose permissions count while an API call runs.
 */
class ActingIntegration
{
    /** @var int|null */
    private ?int $integrationId = null;

    /**
     * @template T
     * @param int $integrationId
     * @param callable(): T $call
     * @return T
     */
    public function run(int $integrationId, callable $call): mixed
    {
        $before = $this->integrationId;
        $this->integrationId = $integrationId;
        try {
            return $call();
        } finally {
            $this->integrationId = $before;
        }
    }

    public function getId(): ?int
    {
        return $this->integrationId;
    }
}

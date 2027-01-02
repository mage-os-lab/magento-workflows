<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Model;

use MageOS\Workflows\Model\Editor\EditorConfigPool;

/**
 * Whether workflows can use AI, as the package for it tells the editor. Without that package,
 * both answers are no.
 */
class AiSetup
{
    /** @var array<string, mixed>|null */
    private ?array $config = null;

    public function __construct(
        private readonly EditorConfigPool $configPool
    ) {
    }

    public function isReady(): bool
    {
        return isset($this->getConfig()['endpoints']['aiDraft']);
    }

    public function isMissing(): bool
    {
        return isset($this->getConfig()['notices']['ai']);
    }

    /**
     * The settings of the AI provider, empty for people who may not change them
     */
    public function getUrl(): string
    {
        return (string) ($this->getConfig()['endpoints']['aiSetup'] ?? '');
    }

    /**
     * @return array<string, mixed>
     */
    private function getConfig(): array
    {
        return $this->config ??= $this->configPool->extend([]);
    }
}

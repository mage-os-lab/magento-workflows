<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAi\Model\Config;

use Magento\Framework\Data\OptionSourceInterface;
use MageOS\AiBase\Model\Config\Source\ConfiguredService;

/**
 * The AI providers of the shop, or the first one that works
 */
class ServiceSource implements OptionSourceInterface
{
    public function __construct(
        private readonly ConfiguredService $configuredServices
    ) {
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public function toOptionArray(): array
    {
        return [
            ['value' => '', 'label' => (string) __('Automatic')],
            ...$this->configuredServices->toOptionArray(),
        ];
    }
}

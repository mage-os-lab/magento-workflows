<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Editor;

use MageOS\Workflows\Api\EditorConfigProviderInterface;

/**
 * What optional packages add to the editor, filled through di.xml.
 */
class EditorConfigPool
{
    private const SECTIONS = [
        'endpoints', 'grants', 'limits', 'notices', 'searchWords', 'emailActions', 'todo', 'numbers', 'suggestion',
    ];

    /**
     * @param EditorConfigProviderInterface[] $providers
     */
    public function __construct(
        private readonly array $providers = []
    ) {
    }

    /**
     * @param array<string, mixed> $config the editor's own config, which nobody can replace
     * @return array<string, mixed>
     */
    public function extend(array $config): array
    {
        foreach ($this->providers as $provider) {
            foreach (array_intersect_key($provider->getConfig(), array_flip(self::SECTIONS)) as $section => $added) {
                $own = $config[$section] ?? [];
                $config[$section] = array_replace_recursive($own, $added, $own);
            }
        }
        return $config;
    }
}

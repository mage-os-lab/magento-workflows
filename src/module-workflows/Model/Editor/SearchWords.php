<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Editor;

use MageOS\Workflows\Api\EditorConfigProviderInterface;

/**
 * Everyday words that find a trigger, an action or a value whose name says it
 * differently. Packages add theirs in di.xml, comma-separated and by code.
 */
class SearchWords implements EditorConfigProviderInterface
{
    /**
     * @param array<string, string> $triggers by trigger event
     * @param array<string, string> $actions by action code
     * @param array<string, string> $fields by field name, for values and conditions, or by class for conditions without a field
     */
    public function __construct(
        private readonly array $triggers = [],
        private readonly array $actions = [],
        private readonly array $fields = []
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getConfig(): array
    {
        $fields = $this->translate($this->fields);
        return ['searchWords' => [
            'triggers' => $this->translate($this->triggers),
            'actions' => $this->translate($this->actions),
            'values' => $fields,
            'conditions' => $fields,
        ]];
    }

    /**
     * @param array<string, string> $words
     * @return array<string, string>
     */
    private function translate(array $words): array
    {
        return array_map(static fn (string $text): string => (string) __($text), $words);
    }
}

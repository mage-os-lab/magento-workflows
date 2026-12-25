<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Variable;

use MageOS\Workflows\Api\ConfigFieldTypesInterface;

/**
 * Settings of a step for people: without the marks and the escaping that
 * VariableResolver adds to values for a service.
 */
class ReadableConfig
{
    /**
     * @param array<array-key, mixed> $config filled in
     * @return array<array-key, mixed>
     */
    public static function from(?object $action, array $config): array
    {
        foreach ($action instanceof ConfigFieldTypesInterface ? $action->getConfigFieldTypes() : [] as $name => $type) {
            if (is_string($config[$name] ?? null)) {
                $config[$name] = match ($type) {
                    ConfigFieldTypesInterface::PROMPT => PromptData::unmark($config[$name]),
                    ConfigFieldTypesInterface::MARKUP => strtr(
                        $config[$name],
                        ['&lt;' => '<', '&gt;' => '>', '&amp;' => '&']
                    ),
                    ConfigFieldTypesInterface::EMAIL_TEXT => EmailText::toPlainText($config[$name]),
                    default => $config[$name],
                };
            }
        }
        return $config;
    }
}

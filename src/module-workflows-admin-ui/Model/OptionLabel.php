<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Model;

use Magento\Framework\Data\OptionSourceInterface;

/**
 * Label of a stored code. Codes nobody knows, such as those of a removed package, are shown as
 * they are.
 */
class OptionLabel
{
    /**
     * @param OptionSourceInterface $source the option source owning the code set
     * @param string $value the stored code
     * @return string the matching label, or $value when the source does not know it
     */
    public static function resolve(OptionSourceInterface $source, string $value): string
    {
        if ($value === '') {
            return '';
        }

        foreach ($source->toOptionArray() as $option) {
            if (!is_array($option) || !array_key_exists('value', $option)) {
                continue;
            }
            if ((string) $option['value'] !== $value) {
                continue;
            }
            $label = (string) ($option['label'] ?? '');

            return $label !== '' ? $label : $value;
        }

        return $value;
    }
}

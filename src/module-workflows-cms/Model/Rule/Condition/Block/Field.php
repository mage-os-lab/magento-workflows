<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCms\Model\Rule\Condition\Block;

use MageOS\Workflows\Model\Rule\Condition\Record\AbstractField;

class Field extends AbstractField
{
    public const ENTITY_TYPE = 'cms_block';

    protected const INPUT_TYPES = [
        'entity_id' => 'numeric',
        'is_active' => 'boolean',
        'creation_time' => 'date',
        'update_time' => 'date',
    ];
}

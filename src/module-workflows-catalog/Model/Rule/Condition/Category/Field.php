<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Model\Rule\Condition\Category;

use MageOS\Workflows\Model\Rule\Condition\Record\AbstractField;

class Field extends AbstractField
{
    public const ENTITY_TYPE = 'catalog_category';

    protected const INPUT_TYPES = [
        'entity_id' => 'numeric',
        'parent_id' => 'numeric',
        'level' => 'numeric',
        'is_active' => 'boolean',
        'include_in_menu' => 'boolean',
        'created_at' => 'date',
    ];
}

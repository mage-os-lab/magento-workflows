<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTriggersCore\Service;

use Magento\Framework\Model\AbstractModel;

/**
 * Tells in a save_after observer whether a record was just created.
 *
 * Sales records don't keep isObjectNew() that long, and still look new when
 * the same object is saved again, for example after the email went out.
 */
class FirstSave
{
    /**
     * @var \WeakMap<AbstractModel, bool>
     */
    private \WeakMap $saved;

    public function __construct()
    {
        $this->saved = new \WeakMap();
    }

    /**
     * True once per new record, so ask only once per save
     */
    public function isFirst(AbstractModel $record, string $idField = 'entity_id'): bool
    {
        if (isset($this->saved[$record]) || $record->getOrigData($idField) !== null) {
            return false;
        }
        $this->saved[$record] = true;
        return true;
    }
}

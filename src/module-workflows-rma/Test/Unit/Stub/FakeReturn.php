<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsRma\Test\Unit\Stub;

use MageOS\RMA\Model\RMA;

class FakeReturn extends RMA
{
    /**
     * @param array<string, mixed> $values
     */
    public function __construct(array $values = [])
    {
        $this->_data = $values
            + ['entity_id' => 12, 'increment_id' => 'RMA-12', 'order_id' => 11, 'store_id' => 1, 'status_id' => 1];
    }

    public function getId()
    {
        return $this->getEntityId();
    }
}

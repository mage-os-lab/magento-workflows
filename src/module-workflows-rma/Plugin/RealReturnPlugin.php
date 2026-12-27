<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsRma\Plugin;

use MageOS\Workflows\Model\Lookup\RecordAccess;
use MageOS\Workflows\Model\Variable\VariableCatalog;
use MageOS\WorkflowsRma\Model\ReturnPayload;
use MageOS\WorkflowsRma\Model\Search\ReturnSource;

/**
 * Shows and tests a workflow for returns with the newest return of the chosen
 * order instead of examples. An order without a return keeps the examples.
 */
class RealReturnPlugin
{
    public function __construct(
        private readonly ReturnPayload $returnPayload,
        private readonly RecordAccess $recordAccess
    ) {
    }

    /**
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    public function afterGetSamplePayload(
        VariableCatalog $subject,
        array $result,
        string $triggerType,
        string $triggerRef,
        string $entityType,
        int $entityId
    ): array {
        if ($entityId <= 0 || !str_starts_with($triggerRef, 'sales.return.')
            || !$this->recordAccess->isAllowed(ReturnSource::RECORD_TYPE)
        ) {
            return $result;
        }
        $returnId = $this->returnPayload->getNewestId($entityId);
        $return = $returnId === null ? null : $this->returnPayload->build($returnId);

        return $return === null ? $result : ['return' => $return] + $result;
    }
}

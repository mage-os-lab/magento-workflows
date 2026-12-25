<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Execution;

use Magento\Backend\Model\UrlInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;

/**
 * What a run can say about itself: {{ workflow.run_id }}, {{ workflow.run_url }}
 * and {{ workflow.started_at }}
 */
class RunDetails
{
    public function __construct(
        private readonly UrlInterface $backendUrl
    ) {
    }

    /**
     * @return array{run_id: int, run_url: string, started_at: string}
     */
    public function get(WorkflowExecutionInterface $execution): array
    {
        $id = (int) $execution->getExecutionId();
        return [
            'run_id' => $id,
            // Whoever gets the link signs in first, so it needs no secret key
            'run_url' => $this->backendUrl->getUrl(
                'mageos_workflows/execution/view',
                ['execution_id' => $id, '_nosecret' => true, '_nosid' => true]
            ),
            'started_at' => (string) ($execution->getTriggeredAt() ?: gmdate('Y-m-d H:i:s')),
        ];
    }
}

<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Controller\Adminhtml\Execution;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use MageOS\Workflows\Model\Execution\RunControl;
use MageOS\WorkflowsAdminUi\Controller\Adminhtml\AbstractJsonAction;
use Psr\Log\LoggerInterface;

/**
 * Tries runs again right now, with the live version of the workflow.
 *
 * POST execution_id: one run that waits after an error, failed or was cancelled.
 * POST workflow_id: all runs of a workflow that wait after an error, with failed=1 also
 * those that failed in the last seven days.
 * => {"ok": true, "started": 2, "message": "2 runs are tried again now."}
 */
class RetryNow extends AbstractJsonAction implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::manual_run';

    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        private readonly RunControl $runControl
    ) {
        parent::__construct($context, $logger);
    }

    /**
     * @inheritDoc
     */
    protected function respond(): array
    {
        $executionId = $this->getIntParam('execution_id');
        if ($executionId !== null) {
            $started = (int) $this->runControl->continue($executionId);

            return $this->answer($started, [$started === 1
                ? __('The run is tried again now.')
                : __('This run goes on already.')]);
        }

        $result = $this->runControl->continueAll($this->getWorkflowId(), (bool) $this->getIntParam('failed'));
        $texts = [match ($result['started']) {
            0 => $result['refused'] === [] ? __('No run waits after an error.') : __('No run could be tried again.'),
            1 => __('1 run is tried again now.'),
            default => __('%1 runs are tried again now.', $result['started']),
        }, ...$result['refused']];
        if ($result['isLimited']) {
            $texts[] = __('There are more. Do the same again for the rest.');
        }
        return $this->answer($result['started'], $texts);
    }

    /**
     * @param array<int, string|\Magento\Framework\Phrase> $texts
     * @return array{ok: bool, started: int, message: string}
     */
    private function answer(int $started, array $texts): array
    {
        return ['ok' => true, 'started' => $started, 'message' => implode(' ', array_map('strval', $texts))];
    }
}

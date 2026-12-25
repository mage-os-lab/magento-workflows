<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Observer;

use Magento\Backend\Model\UrlInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Notification\NotifierInterface;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\Engine\CircuitBreaker;
use MageOS\Workflows\Model\Queue\RetryLater;
use Psr\Log\LoggerInterface;

/**
 * Puts one message into the admin's inbox when a workflow starts to have problems:
 * once a week as long as it lasts, and again after a change of the workflow. A step that
 * is tried again has a message of its own, because it can take hours until the run fails.
 */
class TellAboutProblem implements ObserverInterface
{
    private const PAUSE = 7 * 86400;

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly WorkflowRepositoryInterface $workflowRepository,
        private readonly NotifierInterface $notifier,
        private readonly UrlInterface $backendUrl,
        private readonly LoggerInterface $logger,
        private readonly TimezoneInterface $timezone
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute(Observer $observer): void
    {
        /** @var WorkflowExecutionInterface $execution */
        $execution = $observer->getEvent()->getData('execution');
        if ($execution->getMode() !== WorkflowExecutionInterface::MODE_LIVE) {
            return;
        }
        $workflowId = $execution->getWorkflowId();
        $event = $observer->getEvent()->getName();
        $isRetry = $event === RetryLater::EVENT_FIRST;
        try {
            // Claimed first, so that runs failing at the same time write one message
            if (!$isRetry && (!$this->claim($workflowId)
                // A paused workflow has a message of its own
                || $event === CircuitBreaker::EVENT_SUSPENDED)
            ) {
                return;
            }
            $this->notifier->addMajor(
                (string) __('The workflow "%1" has a problem', $this->workflowRepository->getById($workflowId)->getName()),
                // Everybody in the admin reads this, and an error can name a customer. The bell shows 150 letters.
                (string) ($isRetry ? __(
                    'A step didn\'t work and is being tried again since %1. The runs say why. You are told again if a '
                    . 'run fails for good.',
                    $this->timezone->formatDateTime(
                        new \DateTime('now', new \DateTimeZone('UTC')),
                        \IntlDateFormatter::MEDIUM,
                        \IntlDateFormatter::SHORT
                    )
                ) : __(
                    'A run failed. Its runs say why, and you can try them again there. As long as this lasts, you are '
                    . 'told once a week.'
                )),
                // The link has to work for whoever opens it, so it can't have the key of one session
                $this->backendUrl->getUrl('mageos_workflows/execution/index', [
                    '_query' => ['filters[workflow_id]' => $workflowId],
                    '_nosecret' => true,
                ])
            );
        } catch (\Throwable $e) {
            $this->logger->error(
                sprintf('Could not tell that workflow %d has a problem: %s', $workflowId, $e->getMessage()),
                ['exception' => $e]
            );
        }
    }

    private function claim(int $workflowId): bool
    {
        return $this->resourceConnection->getConnection()->update(
            $this->resourceConnection->getTableName('mageos_workflow'),
            ['error_told_at' => gmdate('Y-m-d H:i:s')],
            [
                'workflow_id = ?' => $workflowId,
                'error_told_at IS NULL OR error_told_at <= ?' => gmdate('Y-m-d H:i:s', time() - self::PAUSE),
            ]
        ) > 0;
    }
}

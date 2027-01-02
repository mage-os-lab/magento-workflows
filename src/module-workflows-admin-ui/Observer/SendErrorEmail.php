<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Observer;

use Magento\Backend\Model\UrlInterface;
use Magento\Framework\App\Area;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Mail\Template\TransportBuilder;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\Definition\StepNames;
use MageOS\Workflows\Model\Engine\CircuitBreaker;
use MageOS\Workflows\Model\Queue\RetryLater;
use MageOS\WorkflowsAdminUi\Model\Execution\RecordLinks;
use MageOS\WorkflowsAdminUi\Model\Execution\StepDescriber;
use Psr\Log\LoggerInterface;

/**
 * Tells the shop by email that a workflow has a problem, at most once a week per
 * workflow, that a step is being tried again for the first time, and that a workflow was
 * paused because of its problems.
 */
class SendErrorEmail implements ObserverInterface
{
    private const CONFIG_RECIPIENTS = 'mageos_workflows/notifications/error_email';
    private const TEMPLATE = 'mageos_workflows_error_email';
    private const TEMPLATE_PAUSED = 'mageos_workflows_paused_email';

    private const ADMIN_STORE = 0;

    private const PAUSE = 7 * 86400;
    private const PAUSE_AFTER_MAIL_PROBLEM = 3600;

    public function __construct(
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly ResourceConnection $resourceConnection,
        private readonly WorkflowRepositoryInterface $workflowRepository,
        private readonly RecordLinks $recordLinks,
        private readonly StepDescriber $stepDescriber,
        private readonly StepNames $stepNames,
        private readonly UrlInterface $backendUrl,
        private readonly TransportBuilder $transportBuilder,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute(Observer $observer)
    {
        /** @var WorkflowExecutionInterface $execution */
        $execution = $observer->getEvent()->getData('execution');
        $recipients = $this->getRecipients();
        if ($recipients === [] || $execution->getMode() !== WorkflowExecutionInterface::MODE_LIVE) {
            return;
        }
        $workflowId = $execution->getWorkflowId();
        $isPaused = $observer->getEvent()->getName() === CircuitBreaker::EVENT_SUSPENDED;
        $isRetry = $observer->getEvent()->getName() === RetryLater::EVENT_FIRST;
        try {
            // Claimed before sending, so that runs failing at the same time send one email.
            // Being paused is always worth an email, and it covers the error behind it.
            if ($isPaused) {
                $this->setNotifiedAt(time(), ['workflow_id = ?' => $workflowId]);
            } elseif (!$isRetry && !$this->claim($workflowId)) {
                return;
            }
            $this->send(
                $isPaused ? self::TEMPLATE_PAUSED : self::TEMPLATE,
                $recipients,
                $this->getVariables(
                    $execution,
                    (string) $observer->getEvent()->getData('step_key'),
                    (string) $observer->getEvent()->getData('error')
                )
                + ($isPaused ? ['failed_runs' => (string) $observer->getEvent()->getData('failed_runs')] : [])
                + ($isRetry ? ['is_tried_again' => '1'] : [])
            );
        } catch (\Throwable $e) {
            $this->logger->error(
                sprintf('The error email for workflow %d could not be sent: %s', $workflowId, $e->getMessage()),
                ['exception' => $e]
            );
            if (!$isRetry) {
                $this->setNotifiedAt(
                    time() - self::PAUSE + self::PAUSE_AFTER_MAIL_PROBLEM,
                    ['workflow_id = ?' => $workflowId]
                );
            }
        }
    }

    /**
     * @return string[]
     */
    private function getRecipients(): array
    {
        $addresses = explode(',', (string) $this->scopeConfig->getValue(self::CONFIG_RECIPIENTS));

        return array_values(array_filter(
            array_map('trim', $addresses),
            static fn (string $address): bool => filter_var($address, FILTER_VALIDATE_EMAIL) !== false
        ));
    }

    private function claim(int $workflowId): bool
    {
        return $this->setNotifiedAt(time(), [
            'workflow_id = ?' => $workflowId,
            'error_notified_at IS NULL OR error_notified_at <= ?' => gmdate('Y-m-d H:i:s', time() - self::PAUSE),
        ]) > 0;
    }

    /**
     * @param array<string, mixed> $where
     */
    private function setNotifiedAt(int $time, array $where): int
    {
        return (int) $this->resourceConnection->getConnection()->update(
            $this->resourceConnection->getTableName('mageos_workflow'),
            ['error_notified_at' => gmdate('Y-m-d H:i:s', $time)],
            $where
        );
    }

    /**
     * @return array<string, string>
     */
    private function getVariables(WorkflowExecutionInterface $execution, string $stepKey, string $error): array
    {
        $executionId = (int) $execution->getExecutionId();
        $context = json_decode((string) $execution->getContext(), true);
        $definition = json_decode((string) $execution->getDefinitionSnapshot(), true);
        $record = $this->recordLinks->get([[
            'execution_id' => $executionId,
            'entity_type' => $context['workflow']['entity_type'] ?? null,
            'entity_id' => $execution->getEntityId(),
        ]])[$executionId];

        return [
            'workflow_name' => $this->workflowRepository->getById($execution->getWorkflowId())->getName(),
            'record' => $record['label'],
            'step' => $stepKey === '' ? '' : $this->stepNames->getName(
                (array) ($definition['steps'][$stepKey] ?? []),
                (string) ($definition['ui']['nodes'][$stepKey]['title'] ?? '')
            ),
            'error' => $this->stepDescriber->redact($error),
            // The link has to work for whoever opens it, so it can't have the key of one session
            'run_url' => $this->backendUrl->getUrl(
                'mageos_workflows/execution/view',
                ['execution_id' => $executionId, '_nosecret' => true]
            ),
        ];
    }

    /**
     * @param string[] $recipients
     * @param array<string, string> $variables
     */
    private function send(string $template, array $recipients, array $variables): void
    {
        $this->transportBuilder
            ->setTemplateIdentifier($template)
            ->setTemplateOptions(['area' => Area::AREA_ADMINHTML, 'store' => self::ADMIN_STORE])
            ->setTemplateVars($variables)
            ->setFromByScope('general', self::ADMIN_STORE)
            ->addTo($recipients);
        $this->transportBuilder->getTransport()->sendMessage();
    }
}

<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Model\Notification;

use Magento\Backend\Model\UrlInterface;
use Magento\Framework\App\Area;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Framework\Notification\NotifierInterface;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\Email\SentEmails;
use MageOS\WorkflowsAdminUi\Model\Execution\RecordLinks;
use MageOS\WorkflowsApprovals\Model\Assignee;
use MageOS\WorkflowsApprovals\Model\DecisionEffects;
use MageOS\WorkflowsApprovals\Model\GateConfigReader;
use Psr\Log\LoggerInterface;

/**
 * Tells people that a workflow waits for their decision, and reminds them: with a message
 * behind the bell, and by email to the person who has to decide and the addresses of the step.
 * The workflow waits even if a message can't be sent.
 */
class ParkNotifier
{
    private const TEMPLATE = 'mageos_workflows_approvals_park_notification';

    public function __construct(
        private readonly NotifierInterface $notifier,
        private readonly TransportBuilder $transportBuilder,
        private readonly UrlInterface $backendUrl,
        private readonly GateConfigReader $gateConfigReader,
        private readonly DecisionEffects $effects,
        private readonly RecordLinks $recordLinks,
        private readonly WorkflowRepositoryInterface $workflowRepository,
        private readonly Assignee $assignee,
        private readonly InboxMessages $inboxMessages,
        private readonly SentEmails $sentEmails,
        private readonly TimezoneInterface $timezone,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @param string $dueAt UTC
     * @param int|null $userId the person who has to decide, if it is only one
     */
    public function notify(
        WorkflowExecutionInterface $execution,
        string $stepKey,
        string $uuid,
        string $question,
        string $instructions,
        string $dueAt,
        ?int $userId = null,
        bool $isReminder = false
    ): void {
        try {
            if ($isReminder) {
                $this->inboxMessages->markAsRead([$uuid]); // the new one takes its place
            }
            // The link has to work for whoever opens it, so it can't have the key of one session
            $url = $this->backendUrl->getUrl(
                'mageos_workflows_approvals/approval/view',
                ['uuid' => $uuid, '_nosecret' => true]
            );
            $workflowName = $this->workflowRepository->getById($execution->getWorkflowId())->getName();
            $due = $this->timezone->formatDateTime(
                new \DateTime($dueAt, new \DateTimeZone('UTC')),
                \IntlDateFormatter::MEDIUM,
                \IntlDateFormatter::SHORT
            );
            $this->addToInbox(
                $isReminder ? (string) __('Reminder: %1', $question) : $question,
                $workflowName,
                $due,
                $url
            );
            $addresses = $this->getAddresses($execution, $stepKey, (int) $userId);
            if ($addresses !== []) {
                $variables = [
                    'question' => $question,
                    'instructions' => $instructions,
                    'workflow_name' => $workflowName,
                    'record' => $this->getRecord($execution),
                    'due' => $due,
                    'url' => $url,
                    'is_reminder' => $isReminder ? '1' : '',
                ] + $this->getEffects((int) $execution->getExecutionId(), $stepKey);
                $this->sentEmails->with(
                    $execution,
                    [],
                    fn () => $this->sendEmails($addresses, (int) $execution->getStoreId(), $variables)
                );
            }
        } catch (\Throwable $e) {
            $this->logFailure($uuid, $e);
        }
    }

    /**
     * @return string[]
     */
    private function getAddresses(WorkflowExecutionInterface $execution, string $stepKey, int $userId): array
    {
        $config = $this->gateConfigReader->getConfigOf($execution, $stepKey);
        $decider = $userId > 0 ? $this->assignee->getEmail($userId) : null;
        // The answer to a question of a template can be several addresses in one text
        $addresses = explode(',', implode(',', [...(array) ($config['notify_emails'] ?? []), ...(array) $decider]));

        return array_values(array_unique(array_filter(
            array_map('trim', $addresses),
            static fn (string $address): bool => (bool) filter_var($address, FILTER_VALIDATE_EMAIL)
        )));
    }

    /**
     * Everybody who uses the admin can see these, so they have nothing from the record but the question
     */
    private function addToInbox(string $question, string $workflowName, string $due, string $url): void
    {
        try {
            $this->notifier->addNotice(
                $question,
                (string) __('The workflow "%1" waits for a decision until %2.', $workflowName, $due),
                $url
            );
        } catch (\Throwable $e) {
            $this->logFailure($url, $e);
        }
    }

    /**
     * @param string[] $addresses
     * @param array<string, string> $variables
     */
    private function sendEmails(array $addresses, int $storeId, array $variables): void
    {
        foreach ($addresses as $address) {
            try {
                $this->transportBuilder
                    ->setTemplateIdentifier(self::TEMPLATE)
                    ->setTemplateOptions(['area' => Area::AREA_FRONTEND, 'store' => $storeId])
                    ->setTemplateVars($variables)
                    ->setFromByScope('general', $storeId)
                    ->addTo($address);
                $this->transportBuilder->getTransport()->sendMessage();
            } catch (\Throwable $e) {
                $this->logFailure($variables['url'], $e);
            }
        }
    }

    /**
     * @return array<string, string>
     */
    private function getEffects(int $executionId, string $stepKey): array
    {
        $definition = $this->gateConfigReader->getDefinition($executionId);

        return $definition === null ? [] : [
            'if_approved' => $this->effects->get($definition, $stepKey, DecisionEffects::APPROVED),
            'if_rejected' => $this->effects->get($definition, $stepKey, DecisionEffects::REJECTED),
            'if_expired' => $this->effects->get($definition, $stepKey, DecisionEffects::EXPIRED),
        ];
    }

    /**
     * Like "Order #000000031, Carla Test, 43.00 USD"
     */
    private function getRecord(WorkflowExecutionInterface $execution): string
    {
        $executionId = (int) $execution->getExecutionId();

        return $this->recordLinks->get([[
            'execution_id' => $executionId,
            'entity_type' => json_decode((string) $execution->getContext(), true)['workflow']['entity_type'] ?? null,
            'entity_id' => $execution->getEntityId(),
        ]])[$executionId]['label'];
    }

    private function logFailure(string $about, \Throwable $e): void
    {
        $this->logger->error(
            sprintf('A message about the approval %s could not be sent: %s', $about, $e->getMessage()),
            ['exception' => $e]
        );
    }
}

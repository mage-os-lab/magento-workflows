<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTriggersCore\Model;

use CloudEvents\V1\CloudEventImmutable;
use Magento\Framework\Exception\NoSuchEntityException;
use MageOS\AsyncEvents\Api\Data\AsyncEventInterface;
use MageOS\AsyncEvents\Helper\NotifierResult;
use MageOS\AsyncEvents\Helper\NotifierResultFactory;
use MageOS\AsyncEvents\Service\AsyncEvent\NotifierInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\DispatcherInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\Engine\FanOutExpander;
use MageOS\Workflows\Model\Engine\FanOutResult;
use MageOS\Workflows\Model\Trigger\TriggerPayload;
use MageOS\Workflows\Model\Trigger\TriggerSettings;
use Psr\Log\LoggerInterface;

/**
 * Gets the events of Async Events for the subscriptions of SubscriptionManager and
 * starts the workflow, or goes on with the runs that wait for the event.
 *
 * An event that starts nothing on purpose, for example because the workflow is
 * turned off or the event is a repeat, counts as delivered. Async Events only
 * tries again after an exception.
 */
class WorkflowNotifier implements NotifierInterface
{
    /**
     * Notifier pool name / subscription metadata value.
     */
    public const NOTIFIER_NAME = 'workflow';

    /**
     * Recipient URL prefix marking a workflow-owned subscription
     * ("workflow:<workflow_id>"), doubling as the ownership marker
     * per docs/10-security.md#subscription-ownership.
     */
    public const RECIPIENT_PREFIX = 'workflow:';

    /**
     * Wait-subscription recipient infix: "workflow:<id>:wait:<event>" marks
     * a subscription created for a wait step rather than the workflow's own
     * trigger. Deliveries on it resume parked executions instead of
     * dispatching new ones.
     */
    public const WAIT_INFIX = ':wait:';
    public const RECORDING_PREFIX = 'workflow:record:';

    public function __construct(
        private readonly DispatcherInterface $dispatcher,
        private readonly NotifierResultFactory $notifierResultFactory,
        private readonly FanOutExpander $fanOutExpander,
        private readonly TriggerPayload $triggerPayload,
        private readonly LoggerInterface $logger,
        private readonly TriggerSettings $triggerSettings,
        private readonly WorkflowRepositoryInterface $workflowRepository,
        private readonly ?EventRecorder $recorder = null
    ) {
    }

    /**
     * @inheritDoc
     */
    public function notify(AsyncEventInterface $asyncEvent, CloudEventImmutable $event): NotifierResult
    {
        $name = (string) $asyncEvent->getEventName();
        if ((string) $asyncEvent->getRecipientUrl() === self::RECORDING_PREFIX . $name) {
            try {
                $this->recorder?->capture($name, $this->triggerPayload->identify($name, $this->extractPayload($event)));
            } catch (\Throwable) {
                // A failed preview must never retry, block another subscriber or log the payload.
                $this->logger->warning('Unable to capture an event for a workflow test.');
            }
            return $this->buildResult($asyncEvent, true, ['status' => 'preview']);
        }
        if (!$this->isMeantFor($asyncEvent, $this->extractPayload($event))) {
            return $this->buildResult($asyncEvent, true, [
                'status' => 'skipped',
                'reason' => 'The workflow asks for another number in its start',
            ]);
        }
        $data = $this->triggerPayload->identify(
            (string) $asyncEvent->getEventName(),
            $this->extractPayload($event)
        );

        $waitTarget = $this->extractWaitTarget($asyncEvent);
        if ($waitTarget !== null) {
            return $this->notifyWait($asyncEvent, $waitTarget[0], $waitTarget[1], $data);
        }

        $workflowId = $this->extractWorkflowId($asyncEvent);
        if ($workflowId === null) {
            // Misconfigured subscription: never dispatchable, so do not retry.
            return $this->buildResult($asyncEvent, true, [
                'status' => 'skipped',
                'reason' => sprintf(
                    'Subscription recipient "%s" does not carry a workflow id',
                    (string) $asyncEvent->getRecipientUrl()
                ),
            ]);
        }

        // Trigger-level fan-out: a workflow carrying a fan_out clause
        // expands this one event into per-target executions. The expander
        // returns null for the overwhelming majority — workflows without a
        // fan_out clause — which fall through to the ordinary single dispatch
        // below (the early-exit branch).
        try {
            $fanOut = $this->fanOutExpander->expand(
                $workflowId,
                $data,
                (string) $asyncEvent->getEventName(),
                $this->extractTraceUuid($event)
            );
        } catch (\Throwable $exception) {
            // Pre-expansion failure (relation resolution threw before any child
            // dispatched): report failure so async-events redelivers. Re-expansion
            // is safe — per-child debounce collapses anything already dispatched.
            $this->logger->error(
                sprintf('Workflow #%d fan-out expansion failed: %s', $workflowId, $exception->getMessage()),
                ['exception' => $exception, 'event_name' => (string) $asyncEvent->getEventName()]
            );

            return $this->buildResult($asyncEvent, false, [
                'status' => 'error',
                'workflow_id' => $workflowId,
                'error' => $exception->getMessage(),
            ]);
        }

        if ($fanOut instanceof FanOutResult) {
            // The relation resolved: SUCCESS regardless of per-child skips (those
            // are recorded, not retried — see the mid-expansion failure policy).
            return $this->buildResult($asyncEvent, true, [
                'status' => 'fanned_out',
                'workflow_id' => $workflowId,
                'dispatched' => $fanOut->getDispatched(),
                'skipped' => $fanOut->getSkipped(),
                'truncated' => $fanOut->isTruncated(),
            ]);
        }

        try {
            $execution = $this->dispatcher->dispatch(
                $workflowId,
                $data,
                WorkflowInterface::TRIGGER_TYPE_EVENT
            );
        } catch (\Throwable $exception) {
            $this->logger->error(
                sprintf('Workflow #%d dispatch failed: %s', $workflowId, $exception->getMessage()),
                ['exception' => $exception, 'event_name' => (string) $asyncEvent->getEventName()]
            );

            return $this->buildResult($asyncEvent, false, [
                'status' => 'error',
                'workflow_id' => $workflowId,
                'error' => $exception->getMessage(),
            ]);
        }

        if ($execution instanceof WorkflowExecutionInterface) {
            return $this->buildResult($asyncEvent, true, [
                'status' => 'dispatched',
                'workflow_id' => $workflowId,
                'execution_id' => $execution->getExecutionId(),
                'execution_uuid' => $execution->getUuid(),
            ]);
        }

        // Intentional suppression (disabled, scope mismatch, debounce, loop guard).
        return $this->buildResult($asyncEvent, true, [
            'status' => 'skipped',
            'workflow_id' => $workflowId,
        ]);
    }

    /**
     * A cart that was left for 3 hours starts only the workflows that ask for 3 hours, see TriggerSettings.
     * Steps that wait for the event go by the setting of the shop.
     *
     * @param array<string, mixed> $data
     */
    private function isMeantFor(AsyncEventInterface $asyncEvent, array $data): bool
    {
        $event = (string) $asyncEvent->getEventName();
        if ($this->triggerSettings->getField($event) === null) {
            return true;
        }
        $config = [];
        $workflowId = $this->extractWorkflowId($asyncEvent);
        if ($workflowId !== null) {
            try {
                $definition = json_decode($this->workflowRepository->getById($workflowId)->getDefinition(), true);
                $config = (array) ($definition['trigger_config'] ?? []);
            } catch (NoSuchEntityException) {
                return true; // The dispatcher says so
            }
        }
        return $this->triggerSettings->isMeantFor($event, $data, $config);
    }

    /**
     * Delivery on a wait subscription: resume parked executions instead of
     * dispatching a new one. Zero matches is a normal outcome (nothing was
     * waiting) and must never enter the retry path.
     *
     * @param array<string, mixed> $data
     */
    private function notifyWait(
        AsyncEventInterface $asyncEvent,
        int $workflowId,
        string $event,
        array $data
    ): NotifierResult {
        try {
            $resumed = $this->dispatcher->resumeWaiting($workflowId, $event, $data);
        } catch (\Throwable $exception) {
            $this->logger->error(
                sprintf('Workflow #%d wait resume failed: %s', $workflowId, $exception->getMessage()),
                ['exception' => $exception, 'event_name' => $event]
            );

            return $this->buildResult($asyncEvent, false, [
                'status' => 'error',
                'workflow_id' => $workflowId,
                'wait_event' => $event,
                'error' => $exception->getMessage(),
            ]);
        }

        return $this->buildResult($asyncEvent, true, [
            'status' => 'wait_resumed',
            'workflow_id' => $workflowId,
            'wait_event' => $event,
            'resumed' => $resumed,
        ]);
    }

    /**
     * The trigger snapshot is the CloudEvent payload. Accept an associative
     * array verbatim, decode a JSON-string payload, and treat anything else
     * (null/scalar) as an empty snapshot rather than failing the delivery.
     *
     * @return array<string, mixed>
     */
    private function extractPayload(CloudEventImmutable $event): array
    {
        $payload = $event->getData();
        if (is_string($payload)) {
            $decoded = json_decode($payload, true);
            $payload = is_array($decoded) ? $decoded : [];
        }

        return is_array($payload) ? $payload : [];
    }

    /**
     * Resolves the workflow id from the hidden subscription's recipient URL
     * ("workflow:<id>"). The recipient doubles as the ownership marker, so no
     * extra metadata field is needed.
     */
    private function extractWorkflowId(AsyncEventInterface $asyncEvent): ?int
    {
        $recipient = (string) $asyncEvent->getRecipientUrl();
        if (!str_starts_with($recipient, self::RECIPIENT_PREFIX)) {
            return null;
        }
        $id = substr($recipient, strlen(self::RECIPIENT_PREFIX));

        return ctype_digit($id) && (int) $id > 0 ? (int) $id : null;
    }

    /**
     * The async-events trace UUID of this delivery is the CloudEvent id; it is
     * stamped onto each fanned-out child's origin. An empty id degrades to
     * null and origin_uuid is simply omitted — the rest of origin still travels.
     */
    private function extractTraceUuid(CloudEventImmutable $event): ?string
    {
        $id = $event->getId();

        return $id !== '' ? $id : null;
    }

    /**
     * Parses a wait recipient "workflow:<id>:wait:<event>".
     *
     * @return array{0: int, 1: string}|null [workflow id, event] or null when not a wait recipient
     */
    private function extractWaitTarget(AsyncEventInterface $asyncEvent): ?array
    {
        $recipient = (string) $asyncEvent->getRecipientUrl();
        if (!str_starts_with($recipient, self::RECIPIENT_PREFIX)) {
            return null;
        }
        $rest = substr($recipient, strlen(self::RECIPIENT_PREFIX));
        $infixPos = strpos($rest, self::WAIT_INFIX);
        if ($infixPos === false) {
            return null;
        }
        $id = substr($rest, 0, $infixPos);
        $event = substr($rest, $infixPos + strlen(self::WAIT_INFIX));
        if (!ctype_digit($id) || (int) $id <= 0 || $event === '') {
            return null;
        }

        return [(int) $id, $event];
    }

    /**
     * @param array<string, mixed> $responseData
     */
    private function buildResult(
        AsyncEventInterface $asyncEvent,
        bool $success,
        array $responseData
    ): NotifierResult {
        /** @var NotifierResult $result */
        $result = $this->notifierResultFactory->create();
        $result->setSubscriptionId((int) $asyncEvent->getSubscriptionId());
        $result->setIsSuccessful($success);
        // Only genuine failures (unexpected exceptions) re-enter the async-events
        // retry/backoff path; intentional skips are successful and terminal.
        $result->setIsRetryable(!$success);
        $result->setResponseData((string) json_encode($responseData));
        // Required: async-events reads it for its log and fails without it,
        // which skips every further workflow on the same event. The payload
        // itself is stored with the execution.
        $result->setAsyncEventData(['event_name' => (string) $asyncEvent->getEventName()]);

        return $result;
    }
}

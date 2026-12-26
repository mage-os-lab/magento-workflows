<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsWebhook\Model;

use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Model\Connection\ConnectionStore;
use MageOS\Workflows\Model\Validation\Check\CheckInterface;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\Workflows\Model\Validation\ValidationSubject;

/**
 * A direct message has no shop record to look up and cannot resume a waiting run.
 */
class WebhookCheck implements CheckInterface
{
    public function __construct(
        private readonly ConnectionStore $connections
    ) {
    }

    /**
     * @inheritDoc
     */
    public function check(ValidationSubject $subject, ValidationContext $context): array
    {
        $definition = $subject->getDefinition();
        if ($definition === null) {
            return [];
        }
        $messages = [];
        if (in_array(WebhookStart::EVENT, $definition->getWaitEvents(), true)) {
            $messages[] = ValidationMessage::error(
                'WEBHOOK_WAIT',
                (string) __('Incoming Webhook starts a workflow. It cannot be used in a wait step.')
            );
        }
        if ($subject->getTriggerType() !== WorkflowInterface::TRIGGER_TYPE_EVENT
            || $subject->getTriggerRef() !== WebhookStart::EVENT
        ) {
            return $messages;
        }
        $config = $definition->getTriggerConfig();
        $name = $config['connection'] ?? '';
        if ($context->getWorkflowKind() === ValidationContext::KIND_AGGREGATED) {
            $messages[] = ValidationMessage::error(
                'WEBHOOK_AGGREGATION',
                (string) __('Each incoming message starts a separate run. Choose a workflow without a digest.')
            );
        }
        if (($subject->getEntityType() ?? 'none') !== 'none' || $subject->getFanOut()
            || array_diff_key($config, ['connection' => true]) || !is_string($name)
        ) {
            $messages[] = ValidationMessage::error(
                'WEBHOOK_START',
                (string) __('Incoming Webhook needs a connection without a record or related records.')
            );
        } elseif ($name === '' || !isset($this->connections->getList(WebhookConnection::TYPE)[$name])) {
            $message = (string) __('Choose a connection for Incoming Webhook before turning this workflow on.');
            $messages[] = $subject->isEnabled()
                ? ValidationMessage::error('WEBHOOK_CONNECTION', $message, field: 'connection')
                : ValidationMessage::warning('WEBHOOK_CONNECTION', $message, field: 'connection');
        }
        return $messages;
    }
}

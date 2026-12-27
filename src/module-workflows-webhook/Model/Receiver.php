<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsWebhook\Model;

use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\Connection\ConnectionStore;
use MageOS\Workflows\Model\Engine\Dispatcher;

/**
 * Only the sender's connection is read before verification. A valid signature grants no shop lookup.
 */
class Receiver
{
    public function __construct(
        private readonly ConnectionStore $connections,
        private readonly StoreManagerInterface $stores,
        private readonly WorkflowRepositoryInterface $workflows,
        private readonly Dispatcher $dispatcher
    ) {
    }

    /**
     * Return the same acknowledgement for a duplicate or an inactive destination.
     */
    public function receive(string $body, string $id, string $timestamp, string $signatures): int
    {
        $message = Message::read($body);
        if ($message === null) {
            return 400;
        }
        $secret = $this->connections->getValue($message->connection, WebhookConnection::TYPE);
        if ($secret === null || !Signature::matches($secret, $id, $timestamp, $body, $signatures, time())) {
            return 401;
        }
        try {
            $workflow = $this->workflows->getById($message->workflowId);
            $store = $this->stores->getStore($message->storeCode);
        } catch (NoSuchEntityException) {
            return 202;
        }
        if (!$store->getId() || !$store->getIsActive() || $store->getCode() !== $message->storeCode
            || $workflow->getTriggerType() !== WorkflowInterface::TRIGGER_TYPE_EVENT
            || $workflow->getTriggerRef() !== WebhookStart::EVENT
            || $workflow->getEntityType() !== 'none' || $workflow->getAggregation() !== null || $workflow->getFanOut()
        ) {
            return 202;
        }
        $definition = json_decode($workflow->getDefinition(), true);
        if (($definition['trigger_config']['connection'] ?? null) === $message->connection) {
            $this->dispatcher->dispatchLoaded($workflow, $message->fields((int) $store->getId(), $id));
        }
        return 202;
    }
}

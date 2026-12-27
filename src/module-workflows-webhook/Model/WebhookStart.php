<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsWebhook\Model;

use MageOS\Workflows\Api\TriggerSourceInterface;
use MageOS\Workflows\Model\Connection\ConnectionStore;
use MageOS\Workflows\Model\Trigger\TriggerFormInterface;

/**
 * An external sender gets access only to workflows that explicitly select its connection.
 */
class WebhookStart implements TriggerSourceInterface, TriggerFormInterface
{
    public const EVENT = 'webhook.received';

    public function __construct(
        private readonly ConnectionStore $connections
    ) {
    }

    public function canFire(string $event): bool
    {
        return $event === self::EVENT;
    }

    /**
     * @inheritDoc
     */
    public function getForm(): array
    {
        $choices = [];
        foreach ($this->connections->getList(WebhookConnection::TYPE) as $connection) {
            $choices[] = ['value' => $connection->name, 'label' => $connection->name];
        }
        $summary = (string) __('Message from {connection}');

        return [
            'fields' => [[
                'name' => 'connection',
                'type' => 'select',
                'label' => (string) __('Accept messages from'),
                'required' => true,
                'options' => $choices,
                'help' => $choices === []
                    ? (string) __('Add an incoming webhook in Connections, then reload the editor.')
                    : (string) __('Only this sender can start the workflow. Keep its signing key in Connections.'),
            ]],
            'summary' => $summary,
            'summaryOne' => $summary,
        ];
    }
}

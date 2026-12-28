<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsWebhook\Model;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\UrlInterface;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Workflows\Api\ConnectionTypeInterface;

/**
 * The signing key is stored as a typed connection, separate from outgoing credentials.
 */
class WebhookConnection implements ConnectionTypeInterface
{
    public const TYPE = 'webhook';

    public function __construct(
        private readonly StoreManagerInterface $stores
    ) {
    }

    public function getLabel(): string
    {
        return (string) __('Incoming Webhook');
    }

    public function getDescription(): string
    {
        return (string) __('Let another system start a workflow with a signed message.');
    }

    public function getValueLabel(): string
    {
        return (string) __('Signing key');
    }

    public function isFile(): bool
    {
        return false;
    }

    /**
     * @inheritDoc
     */
    public function getInstructions(): array
    {
        /** @var Store|null $store */
        $store = $this->stores->getDefaultStoreView();
        $url = $store ? $store->getBaseUrl(UrlInterface::URL_TYPE_LINK, true) : '';

        return [
            ['text' => (string) __('In the sending system, set up a Standard Webhooks v1 signing key for this shop.')],
            str_starts_with($url, 'https://') ? [
                'text' => (string) __('Send messages to this address by HTTPS POST.'),
                'copy' => $url . 'workflows_webhook/event/receive/',
            ] : [
                'text' => (string) __('Set up the secure storefront URL to get the HTTPS address for the sender.'),
            ],
            ['text' => (string) __('Paste the signing key here. Use a separate key for each connection.')],
            ['text' => (string) __(
                'Choose Incoming Webhook as the start of your workflow. Select this connection and save the draft.'
            )],
        ];
    }

    /**
     * @inheritDoc
     */
    public function check(string $value): array
    {
        if (Signature::key($value) === null) {
            throw new LocalizedException(__(
                'Enter the signing key from the sender. It starts with whsec_ and contains a Base64 key.'
            ));
        }
        return [];
    }

    /**
     * @inheritDoc
     */
    public function describe(array $details): string
    {
        return (string) __('Signing key format checked. Send a test message to verify delivery.');
    }
}

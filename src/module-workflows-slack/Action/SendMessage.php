<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSlack\Action;

use Magento\Backend\Model\UrlInterface;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\BatchCapableActionInterface;
use MageOS\Workflows\Api\ConfigFieldTypesInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\NeedsSetupInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Model\Action\AbstractAction;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Model\Action\MissingRecordException;
use MageOS\Workflows\Model\Action\OnceGuard;
use MageOS\Workflows\Model\Connection\ConnectionStore;
use MageOS\Workflows\Model\Connection\ServiceException;
use MageOS\Workflows\Model\Engine\LoopItems;
use MageOS\WorkflowsSlack\Model\ChannelOptionSource;
use MageOS\WorkflowsSlack\Model\SlackApi;
use MageOS\WorkflowsSlack\Model\SlackConnection;

/**
 * notify.slack — sends a message to a channel
 */
class SendMessage extends AbstractAction implements
    SimulateableActionInterface,
    BatchCapableActionInterface,
    ConfigFieldTypesInterface,
    NeedsSetupInterface
{
    /** Slack takes 40,000 characters in a text and 3,000 in a block */
    private const MAX_LENGTH = 40000;
    private const MAX_BLOCK_LENGTH = 3000;

    public function __construct(
        private readonly SlackApi $api,
        private readonly ConnectionStore $connectionStore,
        private readonly ChannelOptionSource $channels,
        private readonly LoopItems $loopItems,
        private readonly UrlInterface $backendUrl,
        private readonly OnceGuard $onceGuard
    ) {
    }

    public function getCode(): string
    {
        return 'notify.slack';
    }

    public function getLabel(): string
    {
        return (string) __('Send Slack Message');
    }

    public function getDescription(): string
    {
        return (string) __('Sends a message to a channel of your Slack workspace.');
    }

    public function getGroup(): string
    {
        return (string) __('Notify');
    }

    /**
     * @inheritDoc
     */
    public function getMissingSetup(): ?array
    {
        return $this->connectionStore->getList(SlackConnection::CODE) !== [] ? null : [
            'text' => (string) __('Needs a Slack workspace. None is connected yet.'),
            'path' => 'mageos_workflows/connection/index',
            'resource' => 'MageOS_Workflows::secrets',
        ];
    }

    public function getConfigForm(): array
    {
        return [
            [
                'name' => 'channel',
                'label' => (string) __('Channel'),
                'type' => 'select',
                'required' => true,
                'connection' => SlackConnection::CODE,
                'options_search' => ['source' => 'slack_channels', 'min_chars' => 0],
                'help' => (string) __('Is a private channel missing? Invite your Slack app to it first.'),
            ],
            [
                'name' => 'message',
                'label' => (string) __('Message'),
                'type' => 'textarea',
                'required' => true,
                'placeholder' => (string) __('A new order has come in'),
                'help' => (string) __('Write *bold* or _italic_ like in Slack.'),
            ],
            [
                'name' => 'open_button',
                'label' => (string) __('Add a button that opens the order or product'),
                'type' => 'boolean',
                'required' => false,
                'help' => (string) __('It leads to the admin, so people need an account there.'),
            ],
        ];
    }

    /**
     * @inheritDoc
     */
    public function getConfigFieldTypes(): array
    {
        return ['message' => self::MARKUP];
    }

    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $message = $this->stringConfig($config, 'message');
        $setting = $this->stringConfig($config, 'channel');
        if ($message === null || $setting === null) {
            return $this->missingConfig($setting === null ? 'channel' : 'message');
        }
        $message = $this->shorten($message);
        $name = ConnectionStore::nameIn($setting);
        $channel = substr($setting, strlen($name) + 1);
        $token = $this->connectionStore->getValue($name, SlackConnection::CODE);
        if ($token === null || $channel === '') {
            return ActionResult::failure(
                (string) __('The Slack account "%1" is not connected. Connect it under Marketing > Automation > Connections.', $name)
            );
        }

        if (!$this->onceGuard->claim($ctx, $this->stepKey($ctx))) {
            return ActionResult::skipped((string) __('This message was already sent.'));
        }
        try {
            $button = $this->boolConfig($config, 'open_button') ? $this->getButton($ctx) : null;
            $this->api->postMessage($token, $channel, $message, $button === null ? [] : [
                ...array_map(
                    static fn (string $part): array => [
                        'type' => 'section',
                        'text' => ['type' => 'mrkdwn', 'text' => $part],
                    ],
                    $this->split($message)
                ),
                ['type' => 'actions', 'elements' => [$button]],
            ]);
        } catch (ServiceException $e) {
            $this->onceGuard->release($ctx, $this->stepKey($ctx));
            return ActionResult::failure($e->getMessage(), $e->isTemporary());
        }
        return ActionResult::success();
    }

    public function simulate(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        foreach (['channel', 'message'] as $field) {
            if ($this->stringConfig($config, $field) === null) {
                return $this->missingConfig($field);
            }
        }
        $channel = (string) $config['channel'];

        return $this->simulated((string) __(
            'Send "%1" to %2 in Slack',
            strtr((string) $config['message'], ['&lt;' => '<', '&gt;' => '>', '&amp;' => '&']),
            array_column($this->channels->all(), 'label', 'value')[$channel] ?? $channel
        ));
    }

    /**
     * Most of a long list is better than no message
     */
    private function shorten(string $message): string
    {
        if (mb_strlen($message) <= self::MAX_LENGTH) {
            return $message;
        }
        $message = mb_substr($message, 0, self::MAX_LENGTH - 2);
        foreach (["\n", ' '] as $gap) {
            $end = (int) mb_strrpos($message, $gap);
            if ($end > self::MAX_LENGTH / 2) {
                $message = mb_substr($message, 0, $end);
                break;
            }
        }
        return $message . "\n…";
    }

    /**
     * Blocks of the allowed length, cut after a line or at least after a word if possible
     *
     * @return string[]
     */
    private function split(string $message): array
    {
        $part = '.{1,' . self::MAX_BLOCK_LENGTH . '}';
        preg_match_all("/$part(?=\\n|\\z)|$part(?=\\s)|$part/su", $message, $match);

        return array_values(array_filter(array_map('trim', $match[0]), static fn (string $text): bool => $text !== ''));
    }

    /**
     * @return array<string, mixed>|null null when the run is about something else
     */
    private function getButton(ExecutionContextInterface $ctx): ?array
    {
        // Only pages that open from a link, others lead to the dashboard
        $pages = [
            'sales_order' => ['sales/order/view', 'order_id', __('Open the order')],
            'catalog_product' => ['catalog/product/edit', 'id', __('Open the product')],
        ];
        foreach ($pages as $entityType => [$route, $parameter, $text]) {
            try {
                $id = $this->loopItems->findRecordId($entityType, $ctx);
            } catch (MissingRecordException) {
                $id = null; // an item without a record
            }
            if (!$id) {
                continue;
            }
            return [
                'type' => 'button',
                'text' => ['type' => 'plain_text', 'text' => (string) $text],
                // Whoever clicks signs in first, so the link needs no secret key
                'url' => $this->backendUrl->getUrl($route, [$parameter => $id, '_nosecret' => true, '_nosid' => true]),
            ];
        }
        return null;
    }
}

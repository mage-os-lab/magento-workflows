<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSlack\Model;

use Magento\Framework\Exception\LocalizedException;
use MageOS\Workflows\Api\ConnectionTypeInterface;

/**
 * A Slack workspace, through the bot token of an app the merchant creates there.
 */
class SlackConnection implements ConnectionTypeInterface
{
    public const CODE = 'slack';

    /** The link opens Slack with everything filled in, see https://docs.slack.dev/reference/app-manifest */
    private const MANIFEST = [
        'display_information' => ['name' => 'Shop Workflows'],
        'features' => ['bot_user' => ['display_name' => 'Shop Workflows', 'always_online' => false]],
        // chat:write.public lets it write in public channels without an invitation
        'oauth_config' => [
            'scopes' => ['bot' => ['chat:write', 'chat:write.public', 'channels:read', 'groups:read']],
        ],
        'settings' => [
            'org_deploy_enabled' => false,
            'socket_mode_enabled' => false,
            'token_rotation_enabled' => false,
        ],
    ];

    public function __construct(
        private readonly SlackApi $api
    ) {
    }

    public function getLabel(): string
    {
        return (string) __('Slack');
    }

    public function getDescription(): string
    {
        return (string) __('Sends messages to the channels of your team.');
    }

    public function getValueLabel(): string
    {
        return (string) __('Bot User OAuth Token');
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
        return [
            [
                'text' => (string) __('Create the app in Slack. Name and permissions are already filled in:'),
                'link' => (string) __('Open Slack'),
                'url' => 'https://api.slack.com/apps?new_app=1&manifest_json=' . rawurlencode(
                    (string) json_encode(self::MANIFEST)
                ),
            ],
            ['text' => (string) __('Click "Install to Workspace" and allow it.')],
            [
                'text' => (string) __(
                    'Open "OAuth & Permissions" and copy the "Bot User OAuth Token". It starts with xoxb-.'
                ),
            ],
        ];
    }

    /**
     * @inheritDoc
     */
    public function check(string $value): array
    {
        if (!str_starts_with($value, 'xoxb-')) {
            throw new LocalizedException(
                __('This is not the right token. The "Bot User OAuth Token" of a Slack app starts with xoxb-.')
            );
        }
        $account = $this->api->identify($value);
        // Fails now, and not in the editor, when a permission is missing
        $this->api->getChannels($value);

        return $account;
    }

    /**
     * @inheritDoc
     */
    public function describe(array $details): string
    {
        return ($details['team'] ?? '') === '' || ($details['user'] ?? '') === ''
            ? ''
            : (string) __('Workspace %1, writes as %2', $details['team'], $details['user']);
    }
}

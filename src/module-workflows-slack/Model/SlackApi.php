<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSlack\Model;

use Magento\Framework\Phrase;
use MageOS\Workflows\Model\Connection\ServiceClient;
use MageOS\Workflows\Model\Connection\ServiceException;

/**
 * The calls of the Slack Web API that workflows need, and its errors in plain words.
 *
 * @see https://docs.slack.dev/reference/methods
 */
class SlackApi
{
    /** Slack wants fewer than 1000 per page */
    private const PAGE_SIZE = 999;
    private const MAX_PAGES = 20;
    private const TEMPORARY = [
        'ratelimited', 'rate_limited', 'internal_error', 'fatal_error', 'service_unavailable', 'request_timeout',
    ];

    public function __construct(
        private readonly ServiceClient $client,
        private readonly string $address = 'https://slack.com/api/'
    ) {
    }

    /**
     * Whose token is this?
     *
     * @return array{team: string, user: string}
     * @throws ServiceException
     */
    public function identify(string $token): array
    {
        $answer = $this->call('POST', 'auth.test', $token);

        return ['team' => (string) ($answer['team'] ?? ''), 'user' => (string) ($answer['user'] ?? '')];
    }

    /**
     * All channels the app can see
     *
     * @return array<string, string> ID => name
     * @throws ServiceException
     */
    public function getChannels(string $token): array
    {
        $channels = [];
        $cursor = '';
        for ($page = 0; $page < self::MAX_PAGES; $page++) {
            $answer = $this->call('GET', 'conversations.list?' . http_build_query(array_filter([
                'types' => 'public_channel,private_channel',
                'exclude_archived' => 'true',
                'limit' => self::PAGE_SIZE,
                'cursor' => $cursor,
            ])), $token);
            foreach ((array) ($answer['channels'] ?? []) as $channel) {
                if (is_array($channel) && isset($channel['id'], $channel['name'])) {
                    $channels[(string) $channel['id']] = (string) $channel['name'];
                }
            }
            $cursor = (string) ($answer['response_metadata']['next_cursor'] ?? '');
            if ($cursor === '') {
                break;
            }
        }
        return $channels;
    }

    /**
     * @param array<int, array<string, mixed>> $blocks empty for a plain message
     * @throws ServiceException
     */
    public function postMessage(string $token, string $channel, string $text, array $blocks = []): void
    {
        $message = ['channel' => $channel, 'text' => $text, 'unfurl_links' => false, 'unfurl_media' => false];
        if ($blocks !== []) {
            $message['blocks'] = $blocks;
        }
        $this->call('POST', 'chat.postMessage', $token, $message);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     * @throws ServiceException
     */
    private function call(string $method, string $path, string $token, array $data = []): array
    {
        $answer = $this->client->send(
            'Slack',
            $method,
            $this->address . $path,
            ['Authorization' => 'Bearer ' . $token]
                + ($data === [] ? [] : ['Content-Type' => 'application/json; charset=utf-8']),
            $data === [] ? '' : (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)
        );
        if (($answer->data['ok'] ?? false) === true) {
            return $answer->data;
        }
        $error = (string) ($answer->data['error'] ?? ($answer->status === 429 ? 'ratelimited' : ''));
        throw new ServiceException(
            $this->explain($error, (string) ($answer->data['needed'] ?? ''), $answer->status),
            $answer->status >= 500 || in_array($error, self::TEMPORARY, true)
        );
    }

    private function explain(string $error, string $neededScope, int $status): Phrase
    {
        return match ($error) {
            'invalid_auth', 'not_authed', 'account_inactive', 'token_revoked', 'token_expired', 'no_permission',
            'not_allowed_token_type' => __(
                'Slack doesn\'t accept the token. Copy the current one from your Slack app and enter it under '
                . 'Marketing > Automation > Connections.'
            ),
            'missing_scope' => __(
                'The Slack app lacks the permission "%1". Add it under "OAuth & Permissions" and install the app '
                . 'again.',
                $neededScope
            ),
            'channel_not_found' => __(
                'Slack doesn\'t find the channel. It was deleted, or it is private and your Slack app isn\'t a member. '
                . 'Invite the app to the channel or choose another one.'
            ),
            'not_in_channel' => __(
                'Your Slack app isn\'t a member of this channel. Open the channel in Slack, type /invite and choose '
                . 'the app.'
            ),
            'is_archived' => __('This channel is archived. Choose another one.'),
            'restricted_action', 'restricted_action_read_only_channel', 'restricted_action_thread_only_channel',
            'posting_to_channel_denied', 'access_denied', 'team_access_not_granted' => __(
                'Your Slack workspace doesn\'t let the app write in this channel. Ask an admin of the workspace.'
            ),
            'msg_too_long', 'msg_blocks_too_long' => __('The message is too long for Slack.'),
            'no_text' => __('The message is empty.'),
            'ratelimited', 'rate_limited' => __('Slack gets too many requests at the moment.'),
            default => $error === '' || in_array($error, self::TEMPORARY, true)
                ? __('Slack has a problem at the moment (%1).', $error ?: $status)
                : __('Slack answered with the error "%1".', $error),
        };
    }
}

<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSlack\Model;

use Magento\Framework\App\CacheInterface;
use Magento\Framework\Exception\LocalizedException;
use MageOS\Workflows\Model\Connection\Connection;
use MageOS\Workflows\Model\Connection\ConnectionStore;
use MageOS\Workflows\Model\Option\AbstractOptionSource;

/**
 * The channels of all connected workspaces, as "<connection>/<channel ID>".
 *
 * A picker asks with every key. The list is kept, and loaded again when it is
 * old or doesn't have what someone looks for, such as a new channel.
 */
class ChannelOptionSource extends AbstractOptionSource
{
    private const CACHE_PREFIX = 'mageos_workflows_slack_channels_';
    private const CACHE_SECONDS = 2592000;
    private const MAX_AGE = 900;
    private const MAX_AGE_WITHOUT_RESULT = 20;

    public function __construct(
        private readonly SlackApi $api,
        private readonly ConnectionStore $connectionStore,
        private readonly CacheInterface $cache
    ) {
    }

    public function getCode(): string
    {
        return 'slack_channels';
    }

    /**
     * An entry without a value is a hint, choosing it chooses nothing
     *
     * @inheritDoc
     */
    public function fetch(?string $query = null): array
    {
        $query = ltrim(trim((string) $query), '#');
        $connections = $this->connectionStore->getList(SlackConnection::CODE);
        if ($connections === []) {
            return [[
                'value' => '',
                'label' => (string) __('Connect Slack first, under Marketing > Automation > Connections.'),
            ]];
        }
        $hints = [];
        $options = [];
        foreach ($connections as $connection) {
            try {
                $channels = $this->toOptions($connection, count($connections) > 1, self::MAX_AGE);
                if (self::filter($channels, $query, 1) === []) {
                    $channels = $this->toOptions($connection, count($connections) > 1, self::MAX_AGE_WITHOUT_RESULT);
                }
                array_push($options, ...$channels);
            } catch (LocalizedException $e) {
                $hints[] = ['value' => '', 'label' => $connection->name . ': ' . $e->getMessage()];
            }
        }
        return array_merge($hints, self::filter($options, $query, self::RESULT_LIMIT));
    }

    public function hasValue(string $value): bool
    {
        return in_array($value, array_column($this->fetch($value), 'value'), true);
    }

    /**
     * What is known without asking Slack: names for pages that show a setting
     *
     * @inheritDoc
     */
    protected function loadOptions(): array
    {
        $connections = $this->connectionStore->getList(SlackConnection::CODE);
        $options = [];
        foreach ($connections as $connection) {
            array_push($options, ...$this->toOptions($connection, count($connections) > 1, null));
        }
        return $options;
    }

    /**
     * @param int|null $maxAge seconds, null to never ask Slack
     * @return array<int, array{value: string, label: string}>
     * @throws LocalizedException
     */
    private function toOptions(Connection $connection, bool $withTeam, ?int $maxAge): array
    {
        $options = [];
        $team = $withTeam ? ' (' . ($connection->details['team'] ?? $connection->name) . ')' : '';
        foreach ($this->getChannels($connection, $maxAge) as $id => $name) {
            $options[] = ['value' => $connection->name . '/' . $id, 'label' => '#' . $name . $team];
        }
        return $options;
    }

    /**
     * @return array<string, string> ID => name
     * @throws LocalizedException
     */
    private function getChannels(Connection $connection, ?int $maxAge): array
    {
        // Another token can mean another workspace
        $key = self::CACHE_PREFIX . sha1($connection->name . '|' . $connection->updatedAt);
        $known = json_decode((string) $this->cache->load($key), true);
        $age = time() - (int) ($known['time'] ?? 0);
        if ($maxAge === null || (is_array($known) && $age <= $maxAge)) {
            return (array) ($known['channels'] ?? []);
        }
        $channels = $this->api->getChannels(
            (string) $this->connectionStore->getValue($connection->name, SlackConnection::CODE)
        );
        natcasesort($channels);
        $this->cache->save(
            (string) json_encode(['time' => time(), 'channels' => $channels]),
            $key,
            [],
            self::CACHE_SECONDS
        );
        return $channels;
    }
}

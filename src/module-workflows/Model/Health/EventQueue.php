<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Health;

use Magento\Framework\Amqp\Config as AmqpConfig;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\MessageQueue\Consumer\ConfigInterface as ConsumerConfig;
use Magento\Framework\MessageQueue\Publisher\ConfigInterface as PublisherConfig;
use Magento\Framework\ObjectManagerInterface;
use Psr\Log\LoggerInterface;

/**
 * Whether somebody reads the events that wait in RabbitMQ.
 *
 * RabbitMQ doesn't tell how old a message is. So cron looks every minute and remembers since when events wait
 * without a consumer. A consumer that cron starts for a moment isn't there when somebody looks, but then the
 * events get fewer.
 */
class EventQueue
{
    public const CONSUMER = 'event.trigger.consumer';

    private const QUEUE = 'event.trigger';
    private const CONNECTION = 'amqp';
    private const CACHE_KEY = 'mageos_workflows_event_queue';
    private const CACHE_SECONDS = 3600;
    /** An answer that is younger is good enough for a page: a host that doesn't answer takes seconds */
    private const FRESH_SECONDS = 90;
    /** When nobody looked for longer, nobody knows what happened in between */
    private const MAX_GAP_SECONDS = 300;

    private readonly PublisherConfig $publisherConfig;

    public function __construct(
        private readonly DeploymentConfig $deploymentConfig,
        private readonly ConsumerConfig $consumerConfig,
        private readonly ObjectManagerInterface $objectManager,
        private readonly CacheInterface $cache,
        private readonly LoggerInterface $logger,
        ?PublisherConfig $publisherConfig = null
    ) {
        $this->publisherConfig = $publisherConfig ?? $objectManager->get(PublisherConfig::class);
    }

    /**
     * A reachable, empty queue can mean the publisher sends all events to another connection.
     */
    public function connectionsMatch(): bool
    {
        $publisher = $this->publisherConfig->getPublisher(self::QUEUE);
        $consumer = $this->consumerConfig->getConsumer(self::CONSUMER);

        return $publisher->getConnection()->getName() === $consumer->getConnection();
    }

    /**
     * Whether the consumer of events needs RabbitMQ. mageos-async-events up to 4.x does, even without a host.
     */
    public function usesRabbitMq(): bool
    {
        try {
            return $this->consumerConfig->getConsumer(self::CONSUMER)->getConnection() === self::CONNECTION;
        } catch (\Throwable) {
            return false; // consumer not installed: reported by another check
        }
    }

    public function hasHost(): bool
    {
        return (string) $this->deploymentConfig->get('queue/amqp/host') !== '';
    }

    /**
     * Cron: look now, and remember it
     */
    public function watch(): void
    {
        if ($this->hasHost() && $this->usesRabbitMq()) {
            $this->look();
        }
    }

    /**
     * @return array{isReachable: bool, waiting: int, since: int|null, at: int} "since" is when events started to
     *     wait without anybody who reads them
     */
    public function getState(): array
    {
        $last = $this->load();

        return $last !== null && $this->now() - $last['at'] < self::FRESH_SECONDS ? $last : $this->look();
    }

    /**
     * @return array{isReachable: bool, waiting: int, since: int|null, at: int}
     */
    private function look(): array
    {
        $last = $this->load();
        $now = $this->now();
        $state = ['isReachable' => true, 'waiting' => 0, 'since' => null, 'at' => $now];
        try {
            [$state['waiting'], $consumers] = $this->ask();
            if ($state['waiting'] > 0 && $consumers === 0) {
                $isTheSame = $last !== null && $now - $last['at'] <= self::MAX_GAP_SECONDS
                    && $state['waiting'] >= $last['waiting'];
                $state['since'] = ($isTheSame ? $last['since'] : null) ?? $now;
            }
        } catch (\Throwable $e) {
            $state['isReachable'] = false;
            if ($last === null || $last['isReachable']) { // once, not every minute
                $this->logger->error(
                    sprintf('The queue %s in RabbitMQ can\'t be read: %s', self::QUEUE, $e->getMessage()),
                    ['exception' => $e]
                );
            }
        }
        $this->cache->save((string) json_encode($state), self::CACHE_KEY, [], self::CACHE_SECONDS);

        return $state;
    }

    /**
     * @return array{int, int} waiting messages and connected consumers
     */
    protected function ask(): array
    {
        // A connection of its own: a queue that is missing closes the channel, and others may publish with theirs
        $config = $this->objectManager->create(AmqpConfig::class, ['connectionName' => self::CONNECTION]);
        [, $messages, $consumers] = $config->getChannel()->queue_declare(self::QUEUE, true);

        return [(int) $messages, (int) $consumers];
    }

    protected function now(): int
    {
        return time();
    }

    /**
     * @return array{isReachable: bool, waiting: int, since: int|null, at: int}|null
     */
    private function load(): ?array
    {
        $state = json_decode((string) $this->cache->load(self::CACHE_KEY), true);

        return is_array($state) ? $state : null;
    }
}

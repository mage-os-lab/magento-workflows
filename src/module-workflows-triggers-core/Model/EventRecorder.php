<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTriggersCore\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Encryption\EncryptorInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Workflows\Api\EventRecorderInterface;
use MageOS\Workflows\Model\Trigger\TriggerRegistry;
use MageOS\Workflows\Model\Trigger\TriggerSettings;

/**
 * One five-minute window per administrator. Only recording subscriptions
 * touch this table. One delivery can satisfy several independent listeners.
 */
class EventRecorder implements EventRecorderInterface
{
    private const TTL = 300;
    private const LOCK = 'mageos_workflow_recording';
    private const TABLE = 'mageos_workflow_recording';

    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly EncryptorInterface $encryptor,
        private readonly LockManagerInterface $locks,
        private readonly SubscriptionManager $subscriptions,
        private readonly AsyncEventsTriggerSource $source,
        private readonly TriggerRegistry $triggers,
        private readonly TriggerSettings $settings,
        private readonly StoreManagerInterface $stores
    ) {
    }

    public function supports(string $entity, string $event): bool
    {
        // A test needs the record, and a deleted one is gone
        return $entity !== '' && $entity !== 'none' && !str_ends_with($event, '.deleted')
            && ($this->triggers->getByEvent($event)['entity'] ?? null) === $entity
            && $this->settings->getField($event) === null
            && $this->source->canFire($event);
    }

    /**
     * @inheritDoc
     */
    public function start(int $user, int $workflow, string $event, array $websites): array
    {
        $id = bin2hex(random_bytes(16));
        $this->change(function () use ($user, $workflow, $event, $websites, $id): void {
            $db = $this->resource->getConnection();
            $table = $this->resource->getTableName(self::TABLE);
            $previous = $db->fetchOne($db->select()->from($table, 'event_name')->where('user_id = ?', $user));
            $db->insertOnDuplicate($table, [
                'user_id' => $user,
                'workflow_id' => $workflow,
                'request_id' => $id,
                'event_name' => $event,
                'website_ids' => json_encode($websites, JSON_THROW_ON_ERROR),
                'expires_at' => time() + self::TTL,
                'sample' => null,
            ]);
            $this->subscriptions->record($event, true);
            if ($previous && $previous !== $event) {
                $this->stopIfIdle($previous);
            }
        });
        return ['id' => $id, 'seconds' => self::TTL];
    }

    /**
     * @inheritDoc
     */
    public function take(int $user, int $workflow, string $event, array $websites, string $id): ?array
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);
        $row = $db->fetchRow($db->select()->from($table, ['sample', 'website_ids'])
            ->where('user_id = ?', $user)
            ->where('workflow_id = ?', $workflow)
            ->where('event_name = ?', $event)
            ->where('request_id = ?', $id)
            ->where('expires_at > ?', time()));
        if (!$row || $row['website_ids'] !== json_encode($websites, JSON_THROW_ON_ERROR)) {
            return null;
        }
        if ($row['sample'] === null) {
            return [];
        }
        // Only one reader wins, and a late poll can't remove a newer request.
        if (!$db->delete($table, ['user_id = ?' => $user, 'request_id = ?' => $id])) {
            return null;
        }
        return json_decode($this->encryptor->decrypt($row['sample']), true, 4, JSON_THROW_ON_ERROR);
    }

    public function cancel(int $user, int $workflow, string $id): void
    {
        $this->change(function () use ($user, $workflow, $id): void {
            $db = $this->resource->getConnection();
            $table = $this->resource->getTableName(self::TABLE);
            $event = $db->fetchOne($db->select()->from($table, 'event_name')
                ->where('user_id = ?', $user)
                ->where('workflow_id = ?', $workflow)
                ->where('request_id = ?', $id));
            if ($event) {
                $db->delete($table, ['user_id = ?' => $user, 'request_id = ?' => $id]);
                $this->stopIfIdle($event);
            }
        });
    }

    /**
     * @param array<string, mixed> $data payload after TriggerPayload::identify()
     */
    public function capture(string $event, array $data): void
    {
        $sample = EventSample::read($data);
        $website = $this->recordingWebsite($event, $data);
        $this->change(function () use ($event, $sample, $website): void {
            $db = $this->resource->getConnection();
            $table = $this->resource->getTableName(self::TABLE);
            if ($sample !== null) {
                $rows = $db->fetchPairs($db->select()->from($table, ['user_id', 'website_ids'])
                    ->where('event_name = ?', $event)->where('sample IS NULL')->where('expires_at > ?', time()));
                foreach ($rows as $user => $scope) {
                    $ids = json_decode($scope, true, 3, JSON_THROW_ON_ERROR);
                    if ($ids !== [] && $website !== 0 && !in_array($website, $ids, true)) {
                        continue;
                    }
                    $db->update($table, [
                        'sample' => $this->encryptor->encrypt(json_encode($sample, JSON_THROW_ON_ERROR)),
                    ], ['user_id = ?' => $user, 'sample IS NULL', 'expires_at > ?' => time()]);
                }
            }
            $this->stopIfIdle($event);
        });
    }

    /**
     * Zero means all websites. An unknown origin can only satisfy an unscoped request.
     * Catalog and CMS updates can be global. An invoice always belongs to a store.
     *
     * @param array<string, mixed> $data
     */
    private function recordingWebsite(string $event, array $data): ?int
    {
        $store = $data['store_id'] ?? 0;
        if ($store === 0 || $store === '0') {
            if (str_starts_with($event, 'catalog.') || str_starts_with($event, 'cms.')
                || str_starts_with($event, 'inventory.')
            ) {
                return 0;
            }
            if (str_starts_with($event, 'customer.')) {
                $website = filter_var($data['website_id'] ?? null, FILTER_VALIDATE_INT);
                return $website > 0 ? $website : null;
            }
            return null;
        }
        if (!is_int($store) && (!is_string($store) || !ctype_digit($store))) {
            return null;
        }
        $id = filter_var($store, FILTER_VALIDATE_INT);
        if ($id <= 0) {
            return null;
        }
        try {
            $website = (int) $this->stores->getStore($id)->getWebsiteId();
            return $website > 0 ? $website : null;
        } catch (NoSuchEntityException) {
            return null;
        }
    }

    /** Abandoned tabs and deleted workflows cannot leave subscriptions running. */
    public function expire(): void
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);
        $now = time();
        $events = $db->fetchCol($db->select()->distinct()->from($table, 'event_name')->where('expires_at <= ?', $now));
        if ($events !== []) {
            $this->change(function () use ($db, $table, $events, $now): void {
                foreach ($events as $event) {
                    $db->delete($table, ['event_name = ?' => $event, 'expires_at <= ?' => $now]);
                    $this->stopIfIdle($event);
                }
            });
        }
    }

    private function stopIfIdle(string $event): void
    {
        $db = $this->resource->getConnection();
        $waiting = $db->fetchOne($db->select()->from($this->resource->getTableName(self::TABLE), 'user_id')
            ->where('event_name = ?', $event)->where('sample IS NULL')->where('expires_at > ?', time())->limit(1));
        if (!$waiting) {
            $this->subscriptions->record($event, false);
        }
    }

    /** Update a window and its shared subscription together, across consumers and tabs. */
    private function change(callable $work): void
    {
        if (!$this->locks->lock(self::LOCK, 2)) {
            throw new LocalizedException(__('Another test is starting. Please try again.'));
        }
        try {
            $db = $this->resource->getConnection();
            $db->beginTransaction();
            try {
                $work();
                $db->commit();
            } catch (\Throwable $e) {
                $db->rollBack();
                throw $e;
            }
        } finally {
            $this->locks->unlock(self::LOCK);
        }
    }
}

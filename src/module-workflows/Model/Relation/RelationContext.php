<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Relation;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\DataObject;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Workflows\Model\Rule\HydrationProviderInterface;
use Psr\Log\LoggerInterface;

/**
 * The records that belong to another one. Always ask here and not the relation itself, because this
 * class
 *
 * - remembers the answer
 * - leaves out records of other websites
 * - keeps to the limit mageos_workflows/guards/relation_cap, except for a fan-out, which has its own
 * - turns an unknown relation or an error into "nothing related" and logs it
 *
 * With isFresh(), which conditions after a delay use, it looks again.
 */
class RelationContext
{
    public const CONFIG_RELATION_CAP = 'mageos_workflows/guards/relation_cap';
    public const DEFAULT_RELATION_CAP = 100;

    /**
     * Memo: "<relation>:<entity_id>" => int[]
     *
     * @var array<string, int[]>
     */
    private array $resolved = [];

    private bool $fresh = false;

    public function __construct(
        private readonly RelationPool $relationPool,
        private readonly StoreManagerInterface $storeManager,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @return int[] related target-entity ids; [] on unknown relation or resolver failure
     */
    public function resolve(string $relationCode, DataObject $source): array
    {
        $entityId = (int) ($source->getData('entity_id') ?? 0);
        try {
            $ids = $this->resolveAll($relationCode, $source);
        } catch (\Throwable $e) {
            // Fail-toward-false: a broken resolver reads as "not related"
            $this->logger->error(sprintf(
                'Workflow relation "%s" failed to resolve for entity %d: %s',
                $relationCode,
                $entityId,
                $e->getMessage()
            ), ['exception' => $e]);
            return [];
        }

        $cap = $this->getCap();
        if (count($ids) > $cap) {
            $this->logger->warning(sprintf(
                'Workflow relation "%s" resolved %d ids for entity %d; capped to %d '
                . '(%s)',
                $relationCode,
                count($ids),
                $entityId,
                $cap,
                self::CONFIG_RELATION_CAP
            ));
            $ids = array_slice($ids, 0, $cap);
        }
        return $ids;
    }

    /**
     * Without the cap and with the resolver's exceptions, for callers that have
     * a limit of their own and can try again later.
     *
     * @return int[]
     */
    public function resolveAll(string $relationCode, DataObject $source): array
    {
        if (!$this->relationPool->has($relationCode)) {
            $this->logger->error(sprintf(
                'Unknown workflow relation "%s"; resolving toward "not related"',
                $relationCode
            ));
            return [];
        }

        $entityId = (int) ($source->getData('entity_id') ?? 0);
        $memoKey = $relationCode . ':' . $entityId;
        if ($entityId > 0 && !$this->fresh && array_key_exists($memoKey, $this->resolved)) {
            return $this->resolved[$memoKey];
        }

        $ids = array_values(array_unique(array_map('intval', $this->relationPool->get($relationCode)->resolveIds(
            $source,
            $this->resolveWebsiteId($source)
        ))));
        if ($entityId > 0) {
            $this->resolved[$memoKey] = $ids;
        }
        return $ids;
    }

    /**
     * Website scope derived from the source entity; null = indeterminable
     * (resolvers then look up unscoped). Customers under global account
     * sharing are deliberately unscoped — the same person is one account
     * across websites (customer/account_share/scope = global).
     */
    public function resolveWebsiteId(DataObject $source): ?int
    {
        if ((string) $source->getData(HydrationProviderInterface::KEY_ENTITY_TYPE)
                === HydrationProviderInterface::TYPE_CUSTOMER
            && (int) $this->scopeConfig->getValue('customer/account_share/scope') === 0
        ) {
            return null;
        }
        $websiteId = $source->getData('website_id');
        if (is_numeric($websiteId)) {
            return (int) $websiteId;
        }
        $storeId = $source->getData('store_id');
        // store_id = 0 is the admin store: manual mass-runs and CLI
        // `workflow:run` dispatch there, and it must not silently resolve to a
        // customer-facing website. A source carrying no positive store is
        // genuinely indeterminable (fail-toward-false in per-website mode).
        if (is_numeric($storeId) && (int) $storeId > 0) {
            try {
                return (int) $this->storeManager->getStore((int) $storeId)->getWebsiteId();
            } catch (\Throwable $e) {
                return null;
            }
        }
        return null;
    }

    /**
     * Resolution cap (mageos_workflows/guards/relation_cap, default 100).
     * Public so the RelatedEntity combine can detect a truncated to-many set
     * (an `ALL` match over a capped list is unknowable — fail toward false).
     */
    public function getCap(): int
    {
        $cap = (int) $this->scopeConfig->getValue(self::CONFIG_RELATION_CAP);
        return $cap > 0 ? $cap : self::DEFAULT_RELATION_CAP;
    }

    /**
     * Threads the surrounding condition's revalidate_entity flag: while
     * fresh, resolve() bypasses (and repopulates) the memo.
     */
    public function setFresh(bool $fresh): void
    {
        $this->fresh = $fresh;
    }

    public function isFresh(): bool
    {
        return $this->fresh;
    }

    /**
     * Clear per-evaluation state (memo + fresh flag) between executions.
     */
    public function reset(): void
    {
        $this->resolved = [];
        $this->fresh = false;
    }
}

<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Model\Product;

use Magento\Catalog\Model\ResourceModel\Product;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\FlagManager;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;
use MageOS\WorkflowsTriggersCore\Service\EventPublisher;
use Psr\Log\LoggerInterface;

/**
 * Special prices that begin on their date, when nobody saves the product. Runs every hour, because midnight isn't
 * everywhere at the same time, but only looks once a new day has begun in a website.
 */
class SaleDetector
{
    /** The last day that was looked at, by store view */
    private const FLAG = 'mageos_workflows_sale_days';

    public function __construct(
        private readonly EventPublisher $eventPublisher,
        private readonly SaleStarts $saleStarts,
        private readonly FlagManager $flagManager,
        private readonly StoreManagerInterface $storeManager,
        private readonly TimezoneInterface $timezone,
        private readonly Product $productResource,
        private readonly ResourceConnection $resourceConnection,
        private readonly LoggerInterface $logger
    ) {
    }

    public function execute(): void
    {
        $lastDays = (array) $this->flagManager->getFlagData(self::FLAG);
        $days = [];
        foreach ($this->eventPublisher->isUsed(SaleStarts::EVENT) ? $this->getStoreIds() : [] as $storeId) {
            $zone = $this->timezone->getConfigTimezone(ScopeInterface::SCOPE_STORE, (string) $storeId);
            $today = (new \DateTimeImmutable('now', new \DateTimeZone($zone)))->format('Y-m-d');
            // Asked for the first time: from now on
            $lastDay = $lastDays[$storeId] ?? $today;
            $days[$storeId] = $today;
            try {
                if ($lastDay < $today) {
                    $this->saleStarts->publish($this->getBeginning($storeId, $lastDay, $today), $storeId);
                }
            } catch (\Throwable $e) {
                // The next run looks again
                $days[$storeId] = $lastDay;
                $this->logger->error('Failed to look for sales: ' . $e->getMessage(), ['exception' => $e]);
            }
        }
        if ($days !== $lastDays) {
            $this->flagManager->saveFlag(self::FLAG, $days);
        }
    }

    /**
     * 0 for the values of all store views, and one store view of every website, because prices and dates belong
     * to a website
     *
     * @return int[]
     */
    private function getStoreIds(): array
    {
        $storeIds = [0];
        foreach ($this->storeManager->getWebsites() as $website) {
            // A website without a store view has none
            $store = $website instanceof Website ? $website->getDefaultStore() : null;
            $storeIds[] = $store ? (int) $store->getId() : 0;
        }
        return array_values(array_unique($storeIds));
    }

    /**
     * @return int[] products with a special price whose first day is after the one and not after the other
     */
    private function getBeginning(int $storeId, string $lastDay, string $today): array
    {
        $attribute = $this->productResource->getAttribute('special_from_date');
        $link = $this->productResource->getLinkField();
        $connection = $this->resourceConnection->getConnection();

        return $attribute === false ? [] : array_map(intval(...), $connection->fetchCol(
            $connection->select()
                ->from(['first_day' => $attribute->getBackendTable()], [])
                ->join(
                    ['main' => $this->resourceConnection->getTableName('catalog_product_entity')],
                    "main.$link = first_day.$link",
                    ['entity_id']
                )
                ->where('first_day.attribute_id = ?', (int) $attribute->getAttributeId())
                ->where('first_day.store_id = ?', $storeId)
                ->where('first_day.value > ?', $lastDay . ' 23:59:59')
                ->where('first_day.value <= ?', $today . ' 23:59:59')
        ));
    }
}

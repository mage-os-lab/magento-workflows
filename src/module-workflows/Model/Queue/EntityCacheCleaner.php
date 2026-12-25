<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Queue;

/**
 * A consumer handles many messages in one process, and Magento's repositories
 * keep every entity they loaded. Clearing them between runs is what makes
 * "is the order still unpaid?" look at the order as it is now.
 */
class EntityCacheCleaner
{
    /** Often enough to keep memory flat, rare enough not to be noticed */
    private const CLEANS_PER_COLLECTION = 10;
    /** Vendors whose classes may be emptied without a reset hook */
    private const NAMESPACES = '~^(Magento|MageOS\\\\CommonAsyncEvents)\\\\~';

    private int $cleans = 0;

    /**
     * @param object[] $caches repositories and registries (di.xml)
     */
    public function __construct(
        private readonly array $caches = []
    ) {
    }

    public function clean(): void
    {
        foreach ($this->caches as $cache) {
            // Magento's own reset hook, available since 2.4.7
            if (method_exists($cache, '_resetState')) {
                $cache->_resetState();
            } else {
                $this->forgetRecords($cache);
            }
        }
        // Orders and their items point at each other. PHP puts off freeing them the longer a
        // process runs, up to a gigabyte after 5,000 messages.
        if (++$this->cleans % self::CLEANS_PER_COLLECTION === 0) {
            gc_collect_cycles();
        }
    }

    /**
     * Some classes keep their records in an array nobody else can empty, before 2.4.7 most of them
     */
    private function forgetRecords(object $cache): void
    {
        for ($class = new \ReflectionClass($cache); $class !== false; $class = $class->getParentClass()) {
            if (!preg_match(self::NAMESPACES, $class->getName())) {
                continue;
            }
            foreach ($class->getProperties() as $property) {
                if ($property->getDeclaringClass()->getName() === $class->getName()
                    && !$property->isStatic()
                    && $property->hasDefaultValue()
                    && $property->getDefaultValue() === []
                ) {
                    $property->setValue($cache, []);
                }
            }
        }
    }
}

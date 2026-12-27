<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Rule;

/**
 * The aggregate providers by record type
 */
class AggregateProviderPool
{
    /**
     * @param array<string, AggregateProviderInterface[]> $providers entity_type => providers
     */
    public function __construct(
        private readonly array $providers = []
    ) {
        foreach ($this->providers as $entityType => $entityProviders) {
            foreach ($entityProviders as $provider) {
                if (!$provider instanceof AggregateProviderInterface) {
                    throw new \InvalidArgumentException(
                        sprintf(
                            'Aggregate provider for entity type "%s" must implement %s',
                            $entityType,
                            AggregateProviderInterface::class
                        )
                    );
                }
            }
        }
    }

    /**
     * @return AggregateProviderInterface[]
     */
    public function getProviders(string $entityType): array
    {
        return $this->providers[$entityType] ?? [];
    }

    /**
     * Merged aggregate-attribute metadata for a target entity type, in
     * provider-registration order.
     *
     * @return array<string, array{label: string, input_type: string}> code => metadata
     */
    public function getAttributeMetadata(string $entityType): array
    {
        $metadata = [];
        foreach ($this->getProviders($entityType) as $provider) {
            foreach ($provider->getAttributeMetadata() as $code => $meta) {
                $metadata[$code] = $meta;
            }
        }
        return $metadata;
    }

    /**
     * Computed aggregate values for one entity, merged across every provider
     * registered for the entity type (absent keys fail toward false).
     *
     * @return array<string, mixed> aggregate code => value
     */
    public function getAggregates(string $entityType, int $entityId): array
    {
        $aggregates = [];
        foreach ($this->getProviders($entityType) as $provider) {
            $aggregates = array_merge($aggregates, $provider->getAggregates($entityId));
        }
        return $aggregates;
    }

    /**
     * What is known about somebody without an account
     *
     * @return array<string, mixed> aggregate code => value
     */
    public function getGuestAggregates(string $entityType, string $email, int $storeId): array
    {
        $aggregates = [];
        foreach ($email === '' ? [] : $this->getProviders($entityType) as $provider) {
            if ($provider instanceof GuestAggregateProviderInterface) {
                $aggregates = array_merge($aggregates, $provider->getGuestAggregates($email, $storeId));
            }
        }
        return $aggregates;
    }
}

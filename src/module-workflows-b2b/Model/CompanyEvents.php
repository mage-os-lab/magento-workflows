<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsB2b\Model;

use MageOS\WorkflowsTriggersCore\Service\EventPublisher;

/**
 * Publishes what happens to companies, for workflows
 */
class CompanyEvents
{
    public function __construct(
        private readonly EventPublisher $eventPublisher,
        private readonly CompanyData $companyData
    ) {
    }

    public function companyCreated(int $companyId): void
    {
        $this->eventPublisher->publishSafely('company.created', fn (): ?array => $this->identify($companyId));
    }

    public function statusChanged(int $companyId, int $from, int $to): void
    {
        $statuses = [
            'from_status' => CompanyData::STATUSES[$from] ?? (string) $from,
            'to_status' => CompanyData::STATUSES[$to] ?? (string) $to,
        ];
        $this->eventPublisher->publishSafely('company.status_changed', function () use ($companyId, $statuses): ?array {
            $company = $this->identify($companyId);

            return $company === null ? null : $company + $statuses;
        });
    }

    public function memberAdded(int $memberId): void
    {
        $this->eventPublisher->publishSafely(
            'company.member_added',
            fn (): ?array => $this->companyData->getMember($memberId)
        );
    }

    public function memberRoleChanged(int $memberId, string $previousRole): void
    {
        $role = ['previous_role' => $previousRole];
        $this->eventPublisher->publishSafely('company.member_role_changed', function () use ($memberId, $role): ?array {
            $member = $this->companyData->getMember($memberId);

            return $member === null ? null : $member + $role;
        });
    }

    public function addressAdded(int $addressId): void
    {
        $this->eventPublisher->publishSafely(
            'company.address_added',
            fn (): ?array => $this->companyData->getAddress($addressId)
        );
    }

    /**
     * The rest of the company's data is loaded when the workflow runs
     *
     * @return array{entity_id: int, store_id: int}|null
     */
    private function identify(int $companyId): ?array
    {
        $company = $this->companyData->getCompany($companyId);

        return $company === null ? null : ['entity_id' => $companyId, 'store_id' => $company['store_id']];
    }
}

<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsB2b\Model;

use MageOS\B2BCompany\Model\Source\CustomerGroup;
use MageOS\B2BCompany\Model\Source\MemberRole;
use MageOS\B2BCompany\Model\Source\Website;

/**
 * The choices for conditions and steps
 */
class CompanyOptions
{
    public function __construct(
        private readonly CustomerGroup $customerGroups,
        private readonly Website $websites,
        private readonly MemberRole $roles
    ) {
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public function getStatuses(): array
    {
        return [
            ['value' => 'pending', 'label' => (string) __('Pending')],
            ['value' => 'approved', 'label' => (string) __('Approved')],
            ['value' => 'rejected', 'label' => (string) __('Rejected')],
            ['value' => 'blocked', 'label' => (string) __('Blocked')],
        ];
    }

    public function getStatusLabel(string $status): string
    {
        return array_column($this->getStatuses(), 'label', 'value')[$status] ?? $status;
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public function getMemberStatuses(): array
    {
        return [
            ['value' => 'invited', 'label' => (string) __('Invited')],
            ['value' => 'active', 'label' => (string) __('Active')],
            ['value' => 'disabled', 'label' => (string) __('Disabled')],
        ];
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public function getRoles(): array
    {
        return $this->toStrings($this->roles->toOptionArray());
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public function getCustomerGroups(): array
    {
        return $this->toStrings($this->customerGroups->toOptionArray());
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public function getWebsites(): array
    {
        return $this->toStrings($this->websites->toOptionArray());
    }

    /**
     * For values that are stored by name
     *
     * @param array<int, array{value: string, label: string}> $options
     * @return array<int, array{value: string, label: string}>
     */
    public function byName(array $options): array
    {
        return array_map(
            static fn (array $option): array => ['value' => $option['label'], 'label' => $option['label']],
            $options
        );
    }

    /**
     * Without the empty choice of the admin forms
     *
     * @param array<int, array<string, mixed>> $options
     * @return array<int, array{value: string, label: string}>
     */
    private function toStrings(array $options): array
    {
        $strings = [];
        foreach ($options as $option) {
            if ((string) $option['value'] !== '') {
                $strings[] = ['value' => (string) $option['value'], 'label' => (string) $option['label']];
            }
        }
        return $strings;
    }
}

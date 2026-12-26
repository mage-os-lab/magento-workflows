<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsB2b\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;

/**
 * Companies, members and addresses with names instead of the numbers the
 * tables hold: a status is "approved", not 2.
 */
class CompanyData
{
    public const ENTITY_TYPE = 'company';

    /** \MageOS\B2BCompany\Model\CompanyStatus */
    public const STATUSES = [1 => 'pending', 2 => 'approved', 3 => 'rejected', 4 => 'blocked'];

    /** \MageOS\B2BCompany\Model\MemberStatus */
    public const MEMBER_STATUSES = [1 => 'invited', 2 => 'active', 3 => 'disabled'];

    public function __construct(
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getCompany(int $companyId): ?array
    {
        $select = $this->select('company')
            ->joinLeft(
                ['customer_group' => $this->getTable('customer_group')],
                'customer_group.customer_group_id = main.customer_group_id',
                ['customer_group' => 'customer_group_code']
            )
            ->joinLeft(
                ['website' => $this->getTable('store_website')],
                'website.website_id = main.website_id',
                ['website' => 'name']
            )
            ->where('main.entity_id = ?', $companyId);
        $company = $this->withStore($select);
        if ($company === null) {
            return null;
        }
        $company['status'] = self::STATUSES[(int) $company['status']] ?? $company['status'];
        return $company;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getMember(int $memberId): ?array
    {
        $select = $this->select('company_member')
            ->join(['company' => $this->getTable('company')], 'company.entity_id = main.company_id', ['website_id'])
            ->joinLeft(
                ['customer' => $this->getTable('customer_entity')],
                'customer.entity_id = main.customer_id',
                ['email', 'firstname', 'lastname']
            )
            ->where('main.member_id = ?', $memberId);
        $member = $this->withStore($select, 'company');
        if ($member === null) {
            return null;
        }
        return [
            'entity_id' => (int) $member['member_id'],
            'company_id' => (int) $member['company_id'],
            'store_id' => $member['store_id'],
            'customer_id' => $member['customer_id'],
            'email' => $member['email'] ?? $member['invite_email'],
            'firstname' => $member['firstname'],
            'lastname' => $member['lastname'],
            'role' => $member['role_code'],
            'status' => self::MEMBER_STATUSES[(int) $member['status']] ?? $member['status'],
            'job_title' => $member['job_title'],
        ];
    }

    /**
     * The member of a company with this email address, active ones first
     *
     * @return array{entity_id: int, status: string}|null
     */
    public function findMember(int $companyId, string $email): ?array
    {
        $connection = $this->resourceConnection->getConnection();
        $select = $this->select('company_member', ['member_id', 'status'])
            ->joinLeft(
                ['customer' => $this->getTable('customer_entity')],
                'customer.entity_id = main.customer_id',
                []
            )
            ->where('main.company_id = ?', $companyId)
            ->where('COALESCE(customer.email, main.invite_email) = ?', $email)
            ->order(new \Zend_Db_Expr('main.status = 2 DESC'))
            ->order('main.member_id DESC')
            ->limit(1);
        $member = $connection->fetchRow($select);

        return !$member ? null : [
            'entity_id' => (int) $member['member_id'],
            'status' => self::MEMBER_STATUSES[(int) $member['status']] ?? '',
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getAddress(int $addressId): ?array
    {
        $select = $this->select('company_address')
            ->join(['company' => $this->getTable('company')], 'company.entity_id = main.company_id', ['website_id'])
            ->where('main.address_id = ?', $addressId);
        $address = $this->withStore($select, 'company');
        if ($address === null) {
            return null;
        }
        unset($address['website_id'], $address['address_id']);
        return ['entity_id' => $addressId] + $address;
    }

    /**
     * The newest companies
     *
     * @return array<int, array{id: int, label: string}>
     */
    public function getRecent(int $limit): array
    {
        $names = $this->resourceConnection->getConnection()->fetchPairs(
            $this->select('company', ['entity_id', 'name'])->order('main.entity_id DESC')->limit($limit)
        );
        return array_map(
            static fn (int $id, string $name): array => ['id' => $id, 'label' => $name],
            array_keys($names),
            array_values($names)
        );
    }

    /**
     * Emails need a store view and workflows can be limited to websites, so a
     * record gets the default store view of the company's website
     *
     * @return array<string, mixed>|null
     */
    private function withStore(Select $select, string $company = 'main'): ?array
    {
        $select
            ->joinLeft(
                ['company_website' => $this->getTable('store_website')],
                'company_website.website_id = ' . $company . '.website_id',
                []
            )
            ->joinLeft(
                ['store_group' => $this->getTable('store_group')],
                'store_group.group_id = company_website.default_group_id',
                ['store_id' => 'default_store_id']
            );
        $row = $this->resourceConnection->getConnection()->fetchRow($select);
        if (!$row) {
            return null;
        }
        $row['store_id'] = (int) $row['store_id'];
        return $row;
    }

    /**
     * @param string|string[] $columns
     */
    private function select(string $table, string|array $columns = '*'): Select
    {
        return $this->resourceConnection->getConnection()->select()
            ->from(['main' => $this->getTable($table)], $columns);
    }

    private function getTable(string $name): string
    {
        return $this->resourceConnection->getTableName($name);
    }
}

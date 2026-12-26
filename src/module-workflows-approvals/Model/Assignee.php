<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Model;

use Magento\Framework\App\ResourceConnection;
use MageOS\WorkflowsApprovals\Api\ApprovalAuthorizationInterface;
use MageOS\WorkflowsApprovals\Api\Data\ApprovalInterface;

/**
 * Who has to decide: one person, everybody with a role, or everybody with the permission.
 * A person or role that no longer exists doesn't open the decision for others. A workflow names the
 * person by username, a question that was asked belongs to the account: usernames can change hands.
 */
class Assignee
{
    /** @var array<int, string|null> */
    private array $names = [];

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly ApprovalAuthorizationInterface $authorization
    ) {
    }

    /**
     * Whether somebody is meant. The permission to decide is checked elsewhere.
     *
     * @param string $actorType 'admin' | 'integration'
     * @param int|null $userId the account behind the username when the question was asked
     */
    public function includes(string $actorType, string $actorId, ?string $role, ?string $username, ?int $userId): bool
    {
        if ((string) $username !== '') {
            return $actorType === ApprovalInterface::DECIDER_ADMIN && (int) $userId > 0 && $actorId === (string) $userId;
        }
        return (string) $role === '' || $this->authorization->actorHoldsRole($actorType, $actorId, (string) $role);
    }

    /**
     * Like "Anna Test", or null for everybody with the permission
     */
    public function getName(?string $role, ?string $username, ?int $userId): ?string
    {
        return match (true) {
            (string) $username !== '' => $this->getNameOfUser((int) $userId) ?? $username,
            (string) $role !== '' => (string) __('Role "%1"', $role),
            default => null,
        };
    }

    public function getRefusal(?string $role, ?string $username, ?int $userId): string
    {
        return (string) ((string) $username !== ''
            ? __('Only %1 can decide this.', $this->getName($role, $username, $userId))
            : __('Only people with the role "%1" can decide this.', $role));
    }

    /**
     * The account a workflow means, null when there is none
     */
    public function getUserId(string $username): ?int
    {
        return (int) ($this->load('username = ?', $username)['user_id'] ?? 0) ?: null;
    }

    /**
     * Where to write to the person who has to decide, null when the account is gone or switched off
     */
    public function getEmail(int $userId): ?string
    {
        $user = $this->load('user_id = ?', $userId);

        return (bool) ($user['is_active'] ?? false) ? $user['email'] : null;
    }

    private function getNameOfUser(int $userId): ?string
    {
        if (!array_key_exists($userId, $this->names)) {
            $user = $this->load('user_id = ?', $userId);
            $this->names[$userId] = $user === null
                ? null
                : (trim($user['firstname'] . ' ' . $user['lastname']) ?: $user['username']);
        }
        return $this->names[$userId];
    }

    /**
     * @return array<string, string|null>|null
     */
    private function load(string $condition, int|string $value): ?array
    {
        $connection = $this->resourceConnection->getConnection();

        return $connection->fetchRow(
            $connection->select()
                ->from($this->resourceConnection->getTableName('admin_user'))
                ->where($condition, $value)
        ) ?: null;
    }
}

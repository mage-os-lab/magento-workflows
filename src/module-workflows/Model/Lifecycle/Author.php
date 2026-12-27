<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Lifecycle;

use Magento\Authorization\Model\UserContextInterface;
use Magento\Framework\App\ResourceConnection;

/**
 * Who is changing a workflow right now, for the version history and the health check.
 */
class Author
{
    public const API = 'api';
    public const SYSTEM = 'system';

    /** @var array<int, string> */
    private array $names = [];

    public function __construct(
        private readonly UserContextInterface $userContext,
        private readonly ResourceConnection $resourceConnection
    ) {
    }

    public function getName(): string
    {
        $userId = (int) $this->userContext->getUserId();
        return match ((int) $this->userContext->getUserType()) {
            UserContextInterface::USER_TYPE_ADMIN => $this->names[$userId] ??= $this->loadUserName($userId),
            UserContextInterface::USER_TYPE_INTEGRATION => self::API,
            default => self::SYSTEM,
        };
    }

    /**
     * Keep the two ID spaces separate. A person taking over clears the previous integration and vice versa.
     *
     * @return array{enabled_by: string, enabled_by_id: ?int, enabled_by_integration_id: ?int}
     */
    public function getOwnerData(): array
    {
        $type = (int) $this->userContext->getUserType();
        $id = (int) $this->userContext->getUserId();
        return [
            'enabled_by' => $this->getName(),
            'enabled_by_id' => $type === UserContextInterface::USER_TYPE_ADMIN ? $id : null,
            'enabled_by_integration_id' => $type === UserContextInterface::USER_TYPE_INTEGRATION ? $id : null,
        ];
    }

    /**
     * The stored name in words. Null when nobody was recorded.
     */
    public static function getLabel(?string $author): ?string
    {
        return match ($author) {
            null, '' => null,
            self::API => (string) __('An integration (API)'),
            self::SYSTEM => (string) __('System'),
            default => $author,
        };
    }

    /**
     * First and last name of an admin user, for texts that others read
     */
    public function getFullName(int $userId): string
    {
        $connection = $this->resourceConnection->getConnection();
        $user = (array) $connection->fetchRow(
            $connection->select()
                ->from($this->resourceConnection->getTableName('admin_user'), ['firstname', 'lastname', 'username'])
                ->where('user_id = ?', $userId)
        );
        $name = trim(($user['firstname'] ?? '') . ' ' . ($user['lastname'] ?? ''));

        return $name !== '' ? $name : (string) ($user['username'] ?? __('User %1', $userId));
    }

    private function loadUserName(int $userId): string
    {
        $connection = $this->resourceConnection->getConnection();
        $name = $connection->fetchOne(
            $connection->select()
                ->from($this->resourceConnection->getTableName('admin_user'), 'username')
                ->where('user_id = ?', $userId)
        );
        return $name ? (string) $name : self::SYSTEM;
    }
}

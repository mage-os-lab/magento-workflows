<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Model\Notification;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Module\Manager as ModuleManager;
use Psr\Log\LoggerInterface;

/**
 * The messages behind the bell. One about a decision disappears from there when nobody
 * has to decide any more.
 */
class InboxMessages
{
    private const TABLE = 'adminnotification_inbox';

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly ModuleManager $moduleManager,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @param string[] $uuids of the approvals that are over
     */
    public function markAsRead(array $uuids): void
    {
        if ($uuids === [] || !$this->moduleManager->isEnabled('Magento_AdminNotification')) {
            return;
        }
        try {
            $connection = $this->resourceConnection->getConnection();
            $isAboutThem = [];
            foreach ($uuids as $uuid) {
                // Older messages have the address in their text
                $isAboutThem[] = $connection->quoteInto('CONCAT_WS(\' \', url, description) LIKE ?', '%/uuid/' . $uuid . '/%');
            }
            $connection->update(
                $this->resourceConnection->getTableName(self::TABLE),
                ['is_read' => 1],
                ['is_read = ?' => 0, implode(' OR ', $isAboutThem)]
            );
        } catch (\Throwable $e) {
            // The decision counts, whatever happens to the message about it
            $this->logger->error(
                'A notification about an approval could not be marked as read: ' . $e->getMessage(),
                ['exception' => $e]
            );
        }
    }
}

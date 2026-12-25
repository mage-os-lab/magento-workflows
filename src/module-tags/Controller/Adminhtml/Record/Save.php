<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Controller\Adminhtml\Record;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use MageOS\Tags\Api\TagManagementInterface;
use MageOS\Tags\Controller\Adminhtml\AbstractJsonAction;
use MageOS\Tags\Model\RecordPermission;
use Psr\Log\LoggerInterface;

/**
 * Adds and removes tags of one record.
 *
 * POST type, id, add[], remove[] => {"tags": [...]}
 */
class Save extends AbstractJsonAction implements HttpPostActionInterface
{
    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        private readonly RecordPermission $permission,
        private readonly TagManagementInterface $tagManagement
    ) {
        parent::__construct($context, $logger);
    }

    /**
     * @inheritDoc
     */
    protected function _isAllowed(): bool
    {
        return $this->permission->canChange($this->getText('type'));
    }

    /**
     * @inheritDoc
     */
    protected function respond(): array
    {
        $type = $this->getText('type');
        $recordId = (int) $this->getText('id');
        $add = (array) $this->getRequest()->getParam('add');
        $remove = (array) $this->getRequest()->getParam('remove');
        $tags = $remove !== []
            ? $this->tagManagement->remove($type, $recordId, $remove)
            : $this->tagManagement->getList($type, $recordId);

        return ['tags' => $add !== [] ? $this->tagManagement->add($type, $recordId, $add) : $tags];
    }
}

<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Controller\Adminhtml\Record;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use MageOS\Tags\Controller\Adminhtml\AbstractJsonAction;
use MageOS\Tags\Model\RecordPermission;
use MageOS\Tags\Model\RecordType;
use MageOS\Tags\Model\ResourceModel\Tag;
use Psr\Log\LoggerInterface;

/**
 * Tags to choose from. GET ?type&q => {"tags": [...]}
 */
class Suggest extends AbstractJsonAction implements HttpGetActionInterface
{
    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        private readonly RecordPermission $permission,
        private readonly Tag $tag
    ) {
        parent::__construct($context, $logger);
    }

    /**
     * @inheritDoc
     */
    protected function _isAllowed(): bool
    {
        return $this->permission->canView($this->getText('type'));
    }

    /**
     * @inheritDoc
     */
    protected function respond(): array
    {
        // Other requests of this admin wait as long as the session is open
        $this->_getSession()->writeClose();

        return ['tags' => $this->tag->suggest(RecordType::fromName($this->getText('type')), $this->getText('q'))];
    }
}

<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Observer;

use Magento\Framework\App\RequestInterface;
use Magento\Framework\Event\Observer;
use Magento\Framework\Event\ObserverInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Message\ManagerInterface;
use MageOS\Tags\Api\TagManagementInterface;
use MageOS\Tags\Block\Adminhtml\TagEditor;
use MageOS\Tags\Model\RecordPermission;
use MageOS\Tags\Model\RecordType;

/**
 * A new product gets its tags when it is saved. Later changes save themselves.
 */
class SaveNewProductTagsObserver implements ObserverInterface
{
    public function __construct(
        private readonly RequestInterface $request,
        private readonly RecordPermission $permission,
        private readonly TagManagementInterface $tagManagement,
        private readonly ManagerInterface $messageManager
    ) {
    }

    /**
     * @inheritDoc
     */
    public function execute(Observer $observer): void
    {
        $tags = $this->request->getParam(TagEditor::FORM_FIELD);
        $product = $observer->getData('product');
        if (!is_string($tags) || $tags === '' || !$product || !$product->getId()
            || !$this->permission->canChange(RecordType::Product->value)
        ) {
            return;
        }
        try {
            $this->tagManagement->add(RecordType::Product->value, (int) $product->getId(), explode(',', $tags));
        } catch (LocalizedException $e) {
            // The product is saved, only its tags are not
            $this->messageManager->addErrorMessage($e->getMessage());
        }
    }
}

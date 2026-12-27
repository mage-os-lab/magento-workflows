<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Controller\Adminhtml\Tag;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;
use MageOS\Tags\Model\SelectedRecords;
use MageOS\Tags\Model\TagCatalog;

/**
 * Changes tags for the whole shop, then goes back to the list with a message
 */
abstract class AbstractChange extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Tags::manage';

    public function __construct(
        Action\Context $context,
        protected readonly TagCatalog $tagCatalog,
        private readonly SelectedRecords $selectedRecords
    ) {
        parent::__construct($context);
    }

    /**
     * @return Phrase what happened
     * @throws LocalizedException
     */
    abstract protected function change(): Phrase;

    /**
     * @inheritDoc
     */
    public function execute(): Redirect
    {
        try {
            $this->messageManager->addSuccessMessage((string) $this->change());
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
        }
        return $this->resultRedirectFactory->create()->setPath('mageos_tags/tag/index');
    }

    /**
     * @return int[] the tag from the menu of a row, or those selected in the list
     * @throws LocalizedException
     */
    protected function getTagIds(): array
    {
        $tagId = (int) $this->getRequest()->getParam('id');

        return $tagId > 0 ? [$tagId] : $this->selectedRecords->getTagIds();
    }

    protected function getName(): string
    {
        $name = $this->getRequest()->getParam('name');

        return is_string($name) ? $name : '';
    }
}

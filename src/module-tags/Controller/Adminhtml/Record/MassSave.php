<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Controller\Adminhtml\Record;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Exception\LocalizedException;
use MageOS\Tags\Model\RecordPermission;
use MageOS\Tags\Model\RecordType;
use MageOS\Tags\Model\SelectedRecords;
use MageOS\Tags\Model\TagNames;
use MageOS\Tags\Model\TagWriter;

/**
 * "Add tags" and "Remove tags" in the lists of orders, customers and products
 */
class MassSave extends Action implements HttpPostActionInterface
{
    private const LISTS = [
        'order' => 'sales/order/index',
        'customer' => 'customer/index/index',
        'product' => 'catalog/product/index',
    ];

    public function __construct(
        Action\Context $context,
        private readonly RecordPermission $permission,
        private readonly SelectedRecords $selectedRecords,
        private readonly TagNames $tagNames,
        private readonly TagWriter $tagWriter
    ) {
        parent::__construct($context);
    }

    /**
     * @inheritDoc
     */
    protected function _isAllowed(): bool
    {
        return $this->permission->canChange((string) $this->getRequest()->getParam('type'));
    }

    /**
     * @inheritDoc
     */
    public function execute(): Redirect
    {
        $type = RecordType::from((string) $this->getRequest()->getParam('type'));
        $isRemoval = $this->getRequest()->getParam('mode') === 'remove';
        try {
            $names = $this->tagNames->parse((string) $this->getRequest()->getParam('tags'));
            if ($names === []) {
                throw new LocalizedException(__('Choose at least one tag.'));
            }
            $result = $this->tagWriter->change(
                $type,
                $this->selectedRecords->getIds($type),
                $isRemoval ? [] : $names,
                $isRemoval ? $names : []
            );
            $this->report($type, $isRemoval, count($result['changed']), count($result['full']));
        } catch (LocalizedException $e) {
            $this->messageManager->addErrorMessage($e->getMessage());
        }
        return $this->resultRedirectFactory->create()->setPath(self::LISTS[$type->value]);
    }

    private function report(RecordType $type, bool $isRemoval, int $changed, int $full): void
    {
        if ($changed > 0) {
            $this->messageManager->addSuccessMessage((string) match ($type) {
                RecordType::Order => $changed === 1
                    ? __('The tags of 1 order were changed.')
                    : __('The tags of %1 orders were changed.', $changed),
                RecordType::Customer => $changed === 1
                    ? __('The tags of 1 customer were changed.')
                    : __('The tags of %1 customers were changed.', $changed),
                RecordType::Product => $changed === 1
                    ? __('The tags of 1 product were changed.')
                    : __('The tags of %1 products were changed.', $changed),
            });
        }
        if ($full > 0) {
            $this->messageManager->addErrorMessage((string) __(
                '%1 of the selected entries can\'t take more tags. Up to %2 are possible.',
                $full,
                TagWriter::MAX_TAGS
            ));
        }
        if ($changed === 0 && $full === 0) {
            $this->messageManager->addNoticeMessage((string) ($isRemoval
                ? __('Nothing to do: none of the selected entries has these tags.')
                : __('Nothing to do: the selected entries already have these tags.')));
        }
    }
}

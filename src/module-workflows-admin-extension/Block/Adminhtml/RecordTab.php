<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminExtension\Block\Adminhtml;

use Magento\Backend\Block\Template;
use Magento\Backend\Block\Widget\Tab\TabInterface;
use Magento\Ui\Component\Layout\Tabs\TabInterface as FormTabInterface;

/**
 * A tab on the page of an order, customer or product. The layout says which: entity_type, and
 * id_param with the name of the request parameter.
 */
abstract class RecordTab extends Template implements TabInterface, FormTabInterface
{
    public function getEntityId(): int
    {
        return (int) $this->getRequest()->getParam((string) $this->getData('id_param'));
    }

    protected function getEntityType(): string
    {
        return (string) $this->getData('entity_type');
    }

    protected function getTime(string $utc): string
    {
        return $this->_localeDate->formatDateTime(
            new \DateTime($utc, new \DateTimeZone('UTC')),
            \IntlDateFormatter::MEDIUM,
            \IntlDateFormatter::SHORT
        );
    }

    protected function getRunPageUrl(int $executionId): string
    {
        return $this->getUrl('mageos_workflows/execution/view', ['execution_id' => $executionId]);
    }

    /**
     * @inheritDoc
     */
    public function getTabTitle()
    {
        return $this->getTabLabel();
    }

    /**
     * @inheritDoc
     */
    public function canShowTab()
    {
        return $this->getEntityId() > 0 && $this->_authorization->isAllowed('MageOS_Workflows::view');
    }

    /**
     * @inheritDoc
     */
    public function isHidden()
    {
        return !$this->canShowTab();
    }

    /**
     * @inheritDoc
     */
    public function getTabClass()
    {
        return '';
    }

    /**
     * @inheritDoc
     */
    public function getTabUrl()
    {
        return '#';
    }

    /**
     * @inheritDoc
     */
    public function isAjaxLoaded()
    {
        return false;
    }

    /**
     * @inheritDoc
     */
    protected function _toHtml()
    {
        return $this->_authorization->isAllowed('MageOS_Workflows::view') ? parent::_toHtml() : '';
    }
}

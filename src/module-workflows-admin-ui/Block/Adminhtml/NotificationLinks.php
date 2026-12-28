<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Block\Adminhtml;

use Magento\Backend\Block\Template;

/**
 * The menu behind the bell shows messages as plain text, without their links. This adds them
 * for messages about workflows.
 */
class NotificationLinks extends Template
{
    /**
     * @return array<int, string> message ID => address
     */
    public function getLinks(): array
    {
        // Missing without the module for notifications or the permission for them
        $menu = $this->getLayout()->getBlock('notification.messages');
        $links = [];
        if (is_object($menu) && method_exists($menu, 'getLatestUnreadNotifications')
            && method_exists($menu, 'getUnreadNotificationCount') && $menu->getUnreadNotificationCount() > 0) {
            foreach ($menu->getLatestUnreadNotifications() as $message) {
                $url = (string) $message->getData('url');
                if (str_contains($url, '/mageos_workflows')) {
                    $links[(int) $message->getId()] = $url;
                }
            }
        }
        return $links;
    }

    /**
     * @inheritDoc
     */
    protected function _toHtml()
    {
        return $this->getLinks() === [] ? '' : parent::_toHtml();
    }
}

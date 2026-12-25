<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Trigger;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Phrase;
use Magento\Framework\UrlInterface;

/**
 * What a setting of the shop means for a trigger: "Products from an import don't start it."
 */
class TriggerNotes
{
    /** Of the page with these settings, see etc/adminhtml/system.xml */
    private const ACL = 'MageOS_Workflows::manage';

    public function __construct(
        private readonly TriggerRegistry $triggerRegistry,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly UrlInterface $url,
        private readonly AuthorizationInterface $authorization
    ) {
    }

    /**
     * @return array{text: string, url: string|null, label: string}|null null when there is none, or the setting
     *     is off. The url leads to it, for whoever may change it.
     */
    public function get(string $event): ?array
    {
        $setting = $this->triggerRegistry->getByEvent($event)['setting'] ?? null;
        if (!isset($setting['note']) || !$this->scopeConfig->isSetFlag($setting['path'])) {
            return null;
        }
        [$section, $group] = explode('/', $setting['path']);

        return [
            'text' => (string) new Phrase($setting['note']),
            'url' => $this->authorization->isAllowed(self::ACL)
                ? $this->url->getUrl(
                    'adminhtml/system_config/edit',
                    ['section' => $section, '_fragment' => $section . '_' . $group . '-link']
                )
                : null,
            'label' => (string) __('Change'),
        ];
    }
}

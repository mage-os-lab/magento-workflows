<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Ui\Component;

use Magento\Framework\UrlInterface;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Ui\Component\Action;
use MageOS\Tags\Model\RecordPermission;

/**
 * "Add tags" or "Remove tags" above a list. Opens a dialog that asks which ones.
 */
class MassAction extends Action
{
    /**
     * @param \Magento\Framework\View\Element\UiComponentInterface[] $components
     * @param array<string, mixed> $data
     */
    public function __construct(
        ContextInterface $context,
        private readonly RecordPermission $permission,
        private readonly UrlInterface $urlBuilder,
        array $components = [],
        array $data = []
    ) {
        parent::__construct($context, $components, $data);
    }

    /**
     * @inheritDoc
     */
    public function prepare()
    {
        $config = (array) $this->getData('config');
        $type = (string) ($config['recordType'] ?? '');
        $listing = $this->getContext()->getNamespace();
        $this->setData('config', [
            'url' => $this->urlBuilder->getUrl('mageos_tags/record/massSave', [
                'type' => $type,
                'mode' => $config['mode'] ?? 'add',
            ]),
            'suggestUrl' => $this->urlBuilder->getUrl('mageos_tags/record/suggest', ['type' => $type]),
            'callback' => ['provider' => "$listing.$listing.mageos_tags_dialog", 'target' => 'open'],
            // Magento's lists leave such an action out
            'actionDisable' => !$this->permission->canChange($type),
        ] + $config);
        parent::prepare();
    }
}

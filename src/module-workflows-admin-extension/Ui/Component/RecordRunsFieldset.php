<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminExtension\Ui\Component;

use Magento\Framework\AuthorizationInterface;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Ui\Component\Form\Fieldset;

/**
 * "Workflow runs" in the product form. A new product has none yet.
 */
class RecordRunsFieldset extends Fieldset
{
    /**
     * @param \Magento\Framework\View\Element\UiComponentInterface[] $components
     * @param array<string, mixed> $data
     */
    public function __construct(
        ContextInterface $context,
        private readonly AuthorizationInterface $authorization,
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
        $this->setData('config', [
            'visible' => (int) $this->getContext()->getRequestParam('id') > 0
                && $this->authorization->isAllowed('MageOS_Workflows::view'),
        ] + (array) $this->getData('config'));
        parent::prepare();
    }
}

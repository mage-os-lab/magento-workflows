<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Ui\Component\Listing\Column;

use Magento\Framework\AuthorizationInterface;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use Magento\Ui\Component\Listing\Columns\Column;
use MageOS\Workflows\Model\ResourceModel\WorkflowTags;

class Tags extends Column
{
    /**
     * @param array<string, mixed> $components
     * @param array<string, mixed> $data
     */
    public function __construct(
        ContextInterface $context,
        UiComponentFactory $uiComponentFactory,
        private readonly AuthorizationInterface $authorization,
        private readonly WorkflowTags $tags,
        array $components = [],
        array $data = []
    ) {
        parent::__construct($context, $uiComponentFactory, $components, $data);
    }

    /**
     * @inheritDoc
     */
    public function prepare(): void
    {
        $config = $this->getData('config');
        $config['saveUrl'] = $this->context->getUrl('mageos_workflows/workflow/tags');
        $config['canEdit'] = $this->authorization->isAllowed('MageOS_Workflows::manage');
        // One text, because the browser runs "${...}" inside of lists
        $config['usedTags'] = implode(', ', $this->tags->getAll());
        $config['__disableTmpl'] = ['usedTags' => true];
        $this->setData('config', $config);
        parent::prepare();
    }
}

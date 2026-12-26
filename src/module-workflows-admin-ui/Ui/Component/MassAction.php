<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Ui\Component;

use Magento\Framework\AuthorizationInterface;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentInterface;

/**
 * Offers only what the user may do. Each action says with "aclResource" which permission it takes.
 */
class MassAction extends \Magento\Ui\Component\MassAction
{
    /**
     * @param UiComponentInterface[] $components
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
        $this->components = array_filter($this->components, function (UiComponentInterface $action): bool {
            $permission = $action->getData('config/aclResource');

            return $permission === null || $this->authorization->isAllowed($permission);
        });
        if ($this->components === []) {
            $this->setData('config', ['componentDisabled' => true] + (array) $this->getData('config'));
        }
        parent::prepare();
    }
}

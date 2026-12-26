<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Controller\Adminhtml\Data;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Json;
use MageOS\Workflows\Api\OptionSourceProviderInterface;
use MageOS\WorkflowsAdminUi\Controller\Adminhtml\AbstractJsonAction;
use Psr\Log\LoggerInterface;

/**
 * Choices for a setting while somebody types, in the editor and in the form of a template
 *
 * GET ?source=<code>&q=<text> => {options: [{value, label}]}
 */
class Options extends AbstractJsonAction implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::view';

    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        private readonly OptionSourceProviderInterface $optionSourceProvider
    ) {
        parent::__construct($context, $logger);
    }

    protected function respond(): array|Json
    {
        $this->releaseSession();
        $source = $this->getStringParam('source');
        if ($source === null) {
            return $this->failure(400, __('Missing source'));
        }
        $options = [];
        foreach ($this->optionSourceProvider->getOptions($source, $this->getStringParam('q')) as $option) {
            $options[] = ['value' => $option->getValue(), 'label' => $option->getLabel()];
        }

        return ['options' => $options];
    }
}

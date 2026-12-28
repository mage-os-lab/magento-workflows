<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Controller\Adminhtml\Data;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use MageOS\Workflows\Model\DryRun\EmailPreview as Preview;
use MageOS\Workflows\Model\Lifecycle\WorkflowFields;
use Psr\Log\LoggerInterface;

/**
 * Shows the email of a step as it will arrive. Sends nothing.
 *
 * POST the fields of AbstractTestAction and step_key
 *   => {to, subject, html, notes: [text], testTo: where a test goes unless somebody changes it}
 *
 * @method \Magento\Framework\App\Request\Http getRequest()
 */
class EmailPreview extends AbstractTestAction implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::dry_run';

    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        private readonly Preview $preview,
        private readonly WorkflowFields $fields
    ) {
        parent::__construct($context, $logger);
    }

    /**
     * @inheritDoc
     */
    protected function respond(): array
    {
        $testTo = (string) $this->_auth->getUser()?->getEmail();
        $this->releaseSession();
        return $this->preview->create(
            $this->getTestRequest($this->fields->normalize($this->getRequest()->getPostValue())),
            $this->getStringParam('step_key') ?? ''
        ) + ['testTo' => $testTo];
    }
}

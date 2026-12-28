<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Controller\Adminhtml\Workflow;

use Magento\Backend\App\Action;
use MageOS\Workflows\Model\Lifecycle\WorkflowLifecycle;
use MageOS\Workflows\Model\Template\InstallProvenance;
use MageOS\Workflows\Model\Template\TemplateSourceInterface;
use MageOS\WorkflowsAdminUi\Controller\Adminhtml\AbstractLifecycleAction;
use Psr\Log\LoggerInterface;

/**
 * Stores the posted workflow as a draft, however incomplete. Takes the fields
 * of the classic Save plus expected_version and expected_updated_at, the
 * state the client started from. For a new workflow, template={"code",
 * "version", "parameters"} records where it comes from.
 *
 * @method \Magento\Framework\App\Request\Http getRequest()
 */
class SaveJson extends AbstractLifecycleAction
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::manage';

    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        WorkflowLifecycle $lifecycle,
        private readonly TemplateSourceInterface $templateSource,
        private readonly InstallProvenance $provenance
    ) {
        parent::__construct($context, $logger, $lifecycle);
    }

    /**
     * @inheritDoc
     */
    protected function change(): int
    {
        $existingId = $this->getIntParam('workflow_id');
        $workflowId = $this->lifecycle->saveDraft(
            $existingId,
            $this->getRequest()->getPostValue(),
            $this->getIntParam('expected_version'),
            $this->getStringParam('expected_updated_at'),
            $this->getStringParam('session')
        );
        $template = json_decode((string) $this->getStringParam('template'), true);
        if (!$existingId && is_array($template) && $this->templateSource->has((string) ($template['code'] ?? ''))) {
            $this->provenance->record(
                $workflowId,
                (string) $template['code'],
                (string) ($template['version'] ?? ''),
                array_filter((array) ($template['parameters'] ?? []), 'is_scalar'),
                (string) $this->_auth->getUser()?->getUserName()
            );
        }
        return $workflowId;
    }
}

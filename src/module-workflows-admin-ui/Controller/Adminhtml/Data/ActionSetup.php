<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);


namespace MageOS\WorkflowsAdminUi\Controller\Adminhtml\Data;

use Magento\Backend\App\Action;
use Magento\Backend\Model\UrlInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use MageOS\Workflows\Api\ActionMetadataInterface;
use MageOS\Workflows\Api\NeedsSetupInterface;
use MageOS\Workflows\Model\Action\ActionPermissions;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Lookup\RecordAccess;
use MageOS\Workflows\Model\Template\TemplateNeeds;
use MageOS\WorkflowsAdminUi\Controller\Adminhtml\AbstractJsonAction;
use Psr\Log\LoggerInterface;

/**
 * Check the selected step against local settings. No workflow data or live service test is needed.
 *
 * @method \Magento\Framework\App\Request\Http getRequest()
 */
class ActionSetup extends AbstractJsonAction implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::manage';

    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        private readonly ActionPool $actions,
        private readonly TemplateNeeds $needs,
        private readonly RecordAccess $records,
        private readonly UrlInterface $url
    ) {
        parent::__construct($context, $logger);
    }

    /**
     * @inheritDoc
     */
    protected function _isAllowed(): bool
    {
        return parent::_isAllowed() && $this->_authorization->isAllowed('MageOS_Workflows::view');
    }

    /**
     * @inheritDoc
     */
    protected function respond(): Json
    {
        $this->releaseSession();
        $code = $this->getRequest()->getPostValue('step');
        if (!is_string($code) || $code === '' || strlen($code) > 255) {
            return $this->failure(400, __('Choose a step.'));
        }
        $action = $this->actions->has($code) ? $this->actions->get($code) : null;
        $entities = $action instanceof ActionMetadataInterface ? $action->getApplicableEntities() : [];
        if (!$action instanceof NeedsSetupInterface || !$action instanceof ActionMetadataInterface
            || !ActionPermissions::allows($action, $action->getAclResource(), $this->_authorization->isAllowed(...))
            || ($entities && !array_filter($entities, $this->records->isAllowed(...)))
        ) {
            return $this->failure(404, __('Setup information is unavailable for this step.'));
        }

        $missing = $this->needs->forAction($code);
        $result = $this->json(['missing' => $missing === null ? null : [
            'text' => $missing['text'],
            'url' => $missing['path'] === '' ? '' : $this->url->getUrl($missing['path']),
        ]]);
        $result->setHeader('Cache-Control', 'private, no-store', true);
        return $result;
    }
}

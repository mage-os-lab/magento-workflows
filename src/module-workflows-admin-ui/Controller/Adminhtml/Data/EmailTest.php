<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Controller\Adminhtml\Data;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\Area;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\MailException;
use Magento\Framework\Mail\Template\TransportBuilder;
use MageOS\Workflows\Model\DryRun\EmailPreview as Preview;
use MageOS\Workflows\Model\Lifecycle\WorkflowFields;
use Psr\Log\LoggerInterface;

/**
 * Sends the email of a step to the signed-in admin, or to one other address. Only who may add
 * such a step to a workflow can choose it: the text is posted, too.
 *
 * POST the fields of AbstractTestAction, step_key and to => {ok: true, to}
 *
 * @method \Magento\Framework\App\Request\Http getRequest()
 */
class EmailTest extends AbstractTestAction implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::manual_run';

    /** Prints a finished email */
    private const TEMPLATE = 'mageos_workflows_test_email';

    public function __construct(
        Action\Context $context,
        private readonly LoggerInterface $logger,
        private readonly Preview $preview,
        private readonly WorkflowFields $fields,
        private readonly TransportBuilder $transportBuilder,
        private readonly ScopeConfigInterface $scopeConfig
    ) {
        parent::__construct($context, $logger);
    }

    /**
     * @inheritDoc
     */
    protected function respond(): array
    {
        $own = (string) $this->_auth->getUser()->getEmail();
        $to = trim($this->getStringParam('to') ?? '') ?: $own;
        $this->releaseSession();
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            throw new LocalizedException(__('"%1" is not an email address.', $to));
        }
        $mayChoose = $this->_authorization->isAllowed('MageOS_Workflows::manage')
            && $this->_authorization->isAllowed('MageOS_Workflows::action_notify');
        if (strcasecmp($to, $own) !== 0 && !$mayChoose) {
            throw new LocalizedException(__('You can only send a test to your own address, %1.', $own));
        }
        if ($this->scopeConfig->isSetFlag('system/smtp/disable')) {
            throw new LocalizedException(__('Sending emails is switched off in the configuration.'));
        }
        $email = $this->preview->create(
            $this->getTestRequest($this->fields->normalize($this->getRequest()->getPostValue())),
            $this->getStringParam('step_key') ?? ''
        );
        try {
            $this->transportBuilder
                ->setTemplateIdentifier(self::TEMPLATE)
                ->setTemplateOptions(['area' => Area::AREA_ADMINHTML, 'store' => 0])
                ->setTemplateVars($email)
                ->setFromByScope('general')
                ->addTo($to)
                ->getTransport()
                ->sendMessage();
        } catch (MailException $e) {
            $this->logger->error($e);
            throw new LocalizedException(__('The email could not be sent to %1: %2', $to, $e->getMessage()), $e);
        }
        return ['ok' => true, 'to' => $to];
    }
}

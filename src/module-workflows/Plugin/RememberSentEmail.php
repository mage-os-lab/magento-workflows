<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Plugin;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Mail\EmailMessageInterface;
use Magento\Framework\Mail\TransportInterface;
use Magento\Store\Model\ScopeInterface;
use MageOS\Workflows\Model\Email\SentEmails;

/**
 * Notes the emails that steps of workflows send. Runs around the plugins of other extensions,
 * because some send the email themselves and never call Magento's transport.
 */
class RememberSentEmail
{
    public function __construct(
        private readonly SentEmails $sentEmails,
        private readonly ScopeConfigInterface $scopeConfig
    ) {
    }

    /**
     * @param TransportInterface $subject
     * @param mixed $result
     * @return mixed
     */
    public function afterSendMessage(TransportInterface $subject, mixed $result): mixed
    {
        $message = $subject->getMessage();
        if ($message instanceof EmailMessageInterface
            // Magento leaves without an error when emails are switched off
            && !$this->scopeConfig->isSetFlag('system/smtp/disable', ScopeInterface::SCOPE_STORE)
        ) {
            $this->sentEmails->add($message);
        }
        return $result;
    }
}

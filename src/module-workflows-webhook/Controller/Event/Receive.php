<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsWebhook\Controller\Event;

use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use MageOS\WorkflowsWebhook\Model\Message;
use MageOS\WorkflowsWebhook\Model\Receiver;
use Psr\Log\LoggerInterface;

/**
 * Authentication is by signature over the raw body and delivery headers. No session or form input is used.
 */
class Receive implements HttpPostActionInterface, CsrfAwareActionInterface
{
    public function __construct(
        private readonly Http $request,
        private readonly JsonFactory $jsonFactory,
        private readonly Receiver $receiver,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @inheritDoc
     */
    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return $request instanceof Http && $request->isPost() && $request->isSecure()
            && strtolower(trim(explode(';', (string) $request->getHeader('Content-Type'), 2)[0])) === 'application/json'
            && $request->getHeader('Webhook-Signature') && $request->getHeader('Webhook-Id')
            && $request->getHeader('Webhook-Timestamp');
    }

    /**
     * @inheritDoc
     */
    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return new InvalidRequestException($this->reply(403), []);
    }

    public function execute(): Json
    {
        if (!$this->validateForCsrf($this->request)) {
            return $this->reply(403);
        }
        if ((int) $this->request->getHeader('Content-Length') > Message::MAX_BYTES) {
            return $this->reply(413);
        }
        try {
            $code = $this->receiver->receive(
                (string) $this->request->getContent(),
                (string) $this->request->getHeader('Webhook-Id'),
                (string) $this->request->getHeader('Webhook-Timestamp'),
                (string) $this->request->getHeader('Webhook-Signature')
            );
        } catch (\Throwable $error) {
            $this->logger->error('Incoming workflow message could not be processed.', ['type' => $error::class]);
            $code = 503;
        }
        return $this->reply($code);
    }

    private function reply(int $status): Json
    {
        $result = $this->jsonFactory->create();
        $result->setHttpResponseCode($status);
        $result->setHeader('Cache-Control', 'no-store', true);
        $result->setData(['accepted' => $status === 202]);
        return $result;
    }
}

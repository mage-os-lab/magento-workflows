<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsNewsletter\Controller\Unsubscribe;

use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\App\CsrfAwareActionInterface;
use Magento\Framework\App\Request\Http;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Raw;
use Magento\Framework\Controller\Result\RawFactory;
use Magento\Framework\Controller\Result\Redirect;
use Magento\Framework\Controller\Result\RedirectFactory;
use Magento\Newsletter\Model\Subscriber;
use Magento\Newsletter\Model\SubscriberFactory;
use Psr\Log\LoggerInterface;

/**
 * The address in the List-Unsubscribe header of marketing emails.
 *
 * When somebody clicks "Unsubscribe" in their mail app, the mail provider sends a POST (RFC 8058). It has no
 * session and no form key. As in Magento's own link, the code of the subscriber shows that it is allowed.
 * A mail app that opens the address in a browser gets Magento's own link.
 */
class Index implements HttpGetActionInterface, HttpPostActionInterface, CsrfAwareActionInterface
{
    public function __construct(
        private readonly Http $request,
        private readonly SubscriberFactory $subscriberFactory,
        private readonly RawFactory $rawFactory,
        private readonly RedirectFactory $redirectFactory,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * @inheritDoc
     */
    public function validateForCsrf(RequestInterface $request): ?bool
    {
        return true;
    }

    /**
     * @inheritDoc
     */
    public function createCsrfValidationException(RequestInterface $request): ?InvalidRequestException
    {
        return null;
    }

    public function execute(): Raw|Redirect
    {
        $id = (int) $this->request->getParam('id');
        $code = $this->request->getParam('code');
        $code = is_string($code) ? $code : '';
        if (!$this->request->isPost()) {
            return $this->redirectFactory->create()->setPath(
                'newsletter/subscriber/unsubscribe',
                ['id' => $id, 'code' => $code, '_nosid' => true]
            );
        }
        if ($this->request->getPost('List-Unsubscribe') !== 'One-Click') {
            return $this->reply(400);
        }
        try {
            /** @var Subscriber $subscriber */
            $subscriber = $this->subscriberFactory->create()->load($id);
            // The same answer for a wrong ID and a wrong code
            if ($code === '' || !hash_equals((string) $subscriber->getCode(), $code)) {
                return $this->reply(400);
            }
            $subscriber->unsubscribe();
        } catch (\Throwable $error) {
            $this->logger->error('A one-click unsubscribe failed.', ['exception' => $error]);
            return $this->reply(500);
        }
        return $this->reply(200);
    }

    private function reply(int $status): Raw
    {
        return $this->rawFactory->create()
            ->setHttpResponseCode($status)
            ->setHeader('Content-Type', 'text/plain', true)
            ->setHeader('Cache-Control', 'no-store', true)
            ->setContents($status === 200 ? 'Unsubscribed' : 'Not unsubscribed');
    }
}

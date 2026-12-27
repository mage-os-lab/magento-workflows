<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsWebhook\Test\Integration\Controller;

use Magento\TestFramework\TestCase\AbstractController;
use MageOS\Workflows\Model\Connection\ConnectionManager;
use MageOS\WorkflowsWebhook\Model\WebhookConnection;

/**
 * Check the storefront route without any form key or admin session.
 *
 * @magentoAppArea frontend
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 */
class ReceiveTest extends AbstractController
{
    public function testTheSignedRequestIsAcknowledgedWithoutDisclosingWhetherTheDestinationExists(): void
    {
        $this->post();
        $this->assertSame(202, $this->getResponse()->getHttpResponseCode());
        $this->assertSame(['accepted' => true], $this->answer());
        $this->assertStringContainsString('no-store', $this->getResponse()->getHeader('Cache-Control')->getFieldValue());
    }

    public function testAFormKeyCannotReplaceTheSignature(): void
    {
        $this->getRequest()->setParam('form_key', $this->_objectManager->get(
            \Magento\Framework\Data\Form\FormKey::class
        )->getFormKey());
        $this->post(false);
        $this->assertSame(403, $this->getResponse()->getHttpResponseCode());
        $this->assertSame(['accepted' => false], $this->answer());
    }

    public function testAChangedMessageIsRefusedEvenWithTheRightHeaders(): void
    {
        $this->post(true, true, ' ');
        $this->assertSame(401, $this->getResponse()->getHttpResponseCode());
        $this->assertSame(['accepted' => false], $this->answer());
    }

    public function testPlainHttpCannotDeliverAMessage(): void
    {
        $this->post(true, false);
        $this->assertSame(403, $this->getResponse()->getHttpResponseCode());
        $this->assertSame(['accepted' => false], $this->answer());
    }

    private function post(bool $signed = true, bool $https = true, string $suffix = ''): void
    {
        $key = random_bytes(32);
        $this->_objectManager->get(ConnectionManager::class)
            ->connect('ParcelSender', WebhookConnection::TYPE, 'whsec_' . base64_encode($key));
        $body = '{"type":"ready","data":{"connection":"ParcelSender","workflow_id":4000000000,'
            . '"store":"default","reference":"Parcel 98"}}';
        $request = $this->getRequest();
        $request->getServer()->set('HTTPS', $https ? 'on' : 'off');
        $request->getServer()->set('SERVER_PORT', $https ? 443 : 80);
        $request->setMethod('POST');
        $request->setContent($body . $suffix);
        $headers = $request->getHeaders();
        $headers->addHeaderLine('Content-Type', 'application/json; charset=utf-8');
        $time = (string) time();
        $headers->addHeaderLine('Webhook-Timestamp', $time);
        $headers->addHeaderLine('Webhook-Id', 'msg_98');
        if ($signed) {
            $signature = hash_hmac('sha256', "msg_98.$time.$body", $key, true);
            $headers->addHeaderLine('Webhook-Signature', 'v1,' . base64_encode($signature));
        }
        $this->dispatch('workflows_webhook/event/receive/');
    }

    /**
     * @return array<string, bool>
     */
    private function answer(): array
    {
        return json_decode((string) $this->getResponse()->getBody(), true, 4, JSON_THROW_ON_ERROR);
    }
}

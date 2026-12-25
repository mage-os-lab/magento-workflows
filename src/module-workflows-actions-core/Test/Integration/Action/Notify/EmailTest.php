<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsActionsCore\Test\Integration\Action\Notify;

use Magento\Framework\App\CacheInterface;
use Magento\TestFramework\Helper\Bootstrap;
use Magento\TestFramework\Mail\Template\TransportBuilderMock;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\WorkflowsActionsCore\Action\Notify\Email;
use MageOS\WorkflowsActionsCore\Test\Integration\Action\ActionTestCase;

/**
 * notify.email captured via the integration framework's TransportBuilderMock:
 * template resolution, recipient resolution, and the send-once guard whose
 * entry persists so a redelivery does NOT resend.
 *
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 * @magentoAppArea frontend
 */
class EmailTest extends ActionTestCase
{
    private const RECIPIENT = 'recipient@example.com';
    private const SUBJECT = 'Integration Ad-hoc Subject';

    private Email $action;

    protected function setUp(): void
    {
        $this->action = $this->resolve(Email::class);
    }

    public function testAdhocEmailIsSentAndCaptured(): void
    {
        // The marker of an email that was sent outlives the test
        $ctx = $this->buildContext(1, 1, 's1', uniqid('', true));
        $result = $this->action->execute($ctx, [
            'to' => self::RECIPIENT,
            'subject' => self::SUBJECT,
            'body' => "Line one\nLine two",
        ]);

        $this->assertTrue($result->isSuccess(), $result->getError() ?? '');
        $this->assertSame(1, $result->getOutput()['sent']);

        $message = $this->sentMessage();
        $this->assertNotNull($message, 'TransportBuilderMock must have captured a message');
        $this->assertSame(self::SUBJECT, $message->getSubject(), 'Ad-hoc template must render {{var subject}}');
        $this->assertContains(self::RECIPIENT, $this->recipientEmails($message));
    }

    public function testSendOnceGuardSuppressesRedelivery(): void
    {
        $ctx = $this->buildContext(1, 1, 's1', uniqid('', true));
        $config = ['to' => self::RECIPIENT, 'subject' => self::SUBJECT, 'body' => 'once'];

        $first = $this->action->execute($ctx, $config);
        // Same context => same dedupe key => a redelivered message.
        $second = $this->action->execute($ctx, $config);

        $this->assertTrue($first->isSuccess());
        $this->assertSame(
            ActionResultInterface::STATUS_SKIPPED,
            $second->getStatus(),
            'Send-once guard must suppress the redelivery'
        );
    }

    public function testHtmlIsSentInTheShopDesign(): void
    {
        $ctx = $this->buildContext(1, 0, 's1', uniqid('', true));
        $result = $this->action->execute($ctx, [
            'to' => self::RECIPIENT,
            'content' => 'html',
            'subject' => self::SUBJECT,
            'body_html' => '<h1>Integration heading</h1>',
            'with_layout' => '1',
        ]);

        $this->assertTrue($result->isSuccess(), $result->getError() ?? '');
        $html = quoted_printable_decode((string)$this->sentMessage()?->getBodyText());
        $this->assertStringContainsString('Integration heading</h1>', $html);
        $this->assertStringContainsString('class="footer"', $html);
    }

    public function testInvalidRecipientIsTerminalFailure(): void
    {
        $ctx = $this->buildContext(1);
        $result = $this->action->execute($ctx, [
            'to' => 'not-an-email',
            'subject' => self::SUBJECT,
            'body' => 'x',
        ]);
        $this->assertTrue($result->isFailure());
        $this->assertFalse($result->isRetryable());
    }

    /**
     * A deployment kills the consumer and empties the cache
     */
    public function testNothingIsSentAgainAfterTheCacheWasEmptied(): void
    {
        $ctx = $this->buildContext(1, 1, 's1', uniqid('', true));
        $config = ['to' => self::RECIPIENT, 'subject' => self::SUBJECT, 'body' => 'once'];
        $this->assertTrue($this->action->execute($ctx, $config)->isSuccess());

        $this->resolve(CacheInterface::class)->clean();

        $this->assertSame(
            ActionResultInterface::STATUS_SKIPPED,
            $this->action->execute($ctx, $config)->getStatus()
        );
    }

    private function sentMessage(): ?object
    {
        /** @var TransportBuilderMock $mock */
        $mock = Bootstrap::getObjectManager()->get(TransportBuilderMock::class);
        return $mock->getSentMessage();
    }

    /**
     * @return string[]
     */
    private function recipientEmails(object $message): array
    {
        if (!method_exists($message, 'getTo')) {
            return [];
        }
        $emails = [];
        foreach ((array)$message->getTo() as $address) {
            if (is_object($address) && method_exists($address, 'getEmail')) {
                $emails[] = (string)$address->getEmail();
            } elseif (is_string($address)) {
                $emails[] = $address;
            }
        }
        return $emails;
    }
}

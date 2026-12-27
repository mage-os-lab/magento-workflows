<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Integration\Model\Email;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Mail\AddressConverter;
use Magento\Framework\Mail\EmailMessageInterface;
use Magento\Framework\Mail\EmailMessageInterfaceFactory;
use Magento\Framework\Mail\MimeMessageInterfaceFactory;
use Magento\Framework\Mail\MimePartInterfaceFactory;
use Magento\Framework\Mail\TransportInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Model\Email\SentEmails;
use MageOS\Workflows\Plugin\RememberSentEmail;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;
use PHPUnit\Framework\TestCase;

/**
 * Every email that leaves the shop while a step runs is in the list, and no other one
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 */
class SentEmailsTest extends TestCase
{
    use WorkflowEngineTestTrait;

    public function testRemembersWhatARunSends(): void
    {
        $execution = $this->execution();
        $sentEmails = Bootstrap::getObjectManager()->get(SentEmails::class);

        $this->send('before@example.com', 'Not from a workflow');
        $result = $sentEmails->with($execution, ['Anna@example.com', null], function (): string {
            $this->send('anna@example.com', 'Bestellung über 5 € storniert', 'boss@example.com');

            return 'done';
        });
        $this->send('after@example.com', 'Not from a workflow');

        self::assertSame('done', $result);
        $emails = $sentEmails->getOfRun((int) $execution->getExecutionId());
        self::assertSame(['anna@example.com', 'boss@example.com'], array_column($emails, 'recipient'));
        self::assertSame([true, false], array_column($emails, 'is_to_customer'));
        self::assertSame('Bestellung über 5 € storniert', $emails[0]['subject']);
        self::assertSame([(int) $execution->getExecutionId()], $sentEmails->findRuns('ANNA@', 10));
        self::assertCount(1, $sentEmails->getTo('anna@example.com', 10));
        self::assertSame([], $sentEmails->getTo('before@example.com', 10));
        self::assertSame([], $sentEmails->findRuns('', 10));
    }

    /**
     * @magentoConfigFixture default_store system/smtp/disable 1
     */
    public function testNothingIsSentWhileEmailsAreOff(): void
    {
        $execution = $this->execution();
        $sentEmails = Bootstrap::getObjectManager()->get(SentEmails::class);
        self::assertTrue(Bootstrap::getObjectManager()->get(ScopeConfigInterface::class)->isSetFlag(
            'system/smtp/disable',
            ScopeInterface::SCOPE_STORE
        ));

        $sentEmails->with($execution, [], fn () => $this->send('anna@example.com', 'Hello'));

        self::assertSame([], $sentEmails->getOfRun((int) $execution->getExecutionId()));
    }

    private function execution(): WorkflowExecutionInterface
    {
        $workflow = $this->createWorkflow(['definition' => [
            'schema' => 1, 'entry' => 's', 'steps' => ['s' => ['type' => 'stop']],
        ]]);

        return $this->seedExecution((int) $workflow->getWorkflowId(), $workflow->getDefinition(), 1, 1);
    }

    /**
     * As Magento does it, but without the mail server
     */
    private function send(string $to, string $subject, string ...$bcc): void
    {
        $objectManager = Bootstrap::getObjectManager();
        $converter = $objectManager->get(AddressConverter::class);
        $message = $objectManager->get(EmailMessageInterfaceFactory::class)->create([
            'body' => $objectManager->get(MimeMessageInterfaceFactory::class)->create([
                'parts' => [$objectManager->get(MimePartInterfaceFactory::class)->create(['content' => 'Hello'])],
            ]),
            'to' => [$converter->convert($to)],
            'from' => [$converter->convert('shop@example.com')],
            'bcc' => array_map([$converter, 'convert'], $bcc),
            'subject' => $subject,
        ]);
        $transport = $this->createStub(TransportInterface::class);
        $transport->method('getMessage')->willReturn($message);
        self::assertInstanceOf(EmailMessageInterface::class, $message);

        $objectManager->get(RememberSentEmail::class)->afterSendMessage($transport, null);
    }
}

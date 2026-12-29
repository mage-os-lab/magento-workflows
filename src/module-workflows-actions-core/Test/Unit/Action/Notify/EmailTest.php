<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsActionsCore\Test\Unit\Action\Notify;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\MailException;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Framework\Mail\TransportInterface;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Model\Email\TemplateRenderer;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Model\Rule\AggregateProviderPool;
use MageOS\Workflows\Test\Unit\Stub\FakeOnceGuard;
use MageOS\Workflows\Test\Unit\Stub\StubScopeConfig;
use MageOS\Workflows\Test\Unit\Stub\StubStores;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use MageOS\WorkflowsActionsCore\Action\Notify\Email;
use MageOS\WorkflowsActionsCore\Test\Unit\Action\Notify\Fake\FakeMessage;
use MageOS\WorkflowsActionsCore\Test\Unit\Action\Notify\Fake\FakeSubscriptions;
use PHPUnit\Framework\TestCase;

class EmailTest extends TestCase
{
    private const MAIL = ['to' => 'a@example.com', 'subject' => 'Hi', 'body' => 'Text'];

    private TransportBuilder $builder;
    private FakeOnceGuard $guard;

    public function setUp(): void
    {
        $this->guard = new FakeOnceGuard();
        $this->builder = new class ($this->guard) extends TransportBuilder {
            /** @var array<int, array<string, mixed>> */
            public array $mails = [];
            /** @var int[] number of remembered emails whenever one goes out */
            public array $remembered = [];
            /** @var array<string, \Throwable> address => problem */
            public array $broken = [];
            /** Magento 2.4.8 and later */
            public bool $hasHeaders = true;
            /** @var array<string, mixed> */
            private array $mail = [];

            public function __construct(private readonly FakeOnceGuard $guard)
            {
            }

            public function setTemplateIdentifier($id): self
            {
                $this->mail['template'] = $id;
                return $this;
            }

            public function setTemplateOptions($options): self
            {
                $this->mail['store'] = $options['store'];
                return $this;
            }

            public function setTemplateVars($vars): self
            {
                $this->mail['vars'] = $vars;
                return $this;
            }

            public function setFromByScope($from, $scopeId = null): self
            {
                $this->mail['from'] = $from;
                return $this;
            }

            public function addTo($address, $name = ''): self
            {
                $this->mail['to'][] = $address;
                return $this;
            }

            public function setReplyTo($email, $name = null): self
            {
                $this->mail['reply_to'] = $email;
                return $this;
            }

            public function getTransport()
            {
                [$mail, $this->mail] = [$this->mail, []];
                $message = $this->hasHeaders ? new FakeMessage() : new \stdClass();
                return new class (fn () => $this->send($mail + ['message' => $message]), $message) implements
                    TransportInterface {
                    public function __construct(private readonly \Closure $send, private readonly object $message)
                    {
                    }

                    public function getMessage()
                    {
                        return $this->message;
                    }

                    public function sendMessage(): void
                    {
                        ($this->send)();
                    }
                };
            }

            /**
             * @param array<string, mixed> $mail
             */
            private function send(array $mail): void
            {
                $this->remembered[] = count($this->guard->claimed);
                if (isset($this->broken[$mail['to'][0]])) {
                    throw $this->broken[$mail['to'][0]];
                }
                $this->mails[] = $mail;
            }
        };
    }

    public function testTheTextOfAnEmailIsHtmlAlready(): void
    {
        // The engine escapes it, see VariableResolver
        $result = $this->execute(['body' => "One &lt;b&gt;<br />\nTwo"] + self::MAIL);

        $this->assertSame(['to' => 'a@example.com', 'subject' => 'Hi', 'sent' => 1], $result->getOutput());
        $this->assertSame("One &lt;b&gt;<br />\nTwo", $this->builder->mails[0]['vars']['body']);
        $this->assertSame('mageos_workflows_adhoc', $this->builder->mails[0]['template']);
        $this->assertSame('general', $this->builder->mails[0]['from']);
        $this->assertFalse(isset($this->builder->mails[0]['reply_to']));
    }

    public function testHtmlIsSentAsItIs(): void
    {
        $this->execute([
            'content' => 'html',
            'body_html' => '<h1>Hi</h1>',
            'with_layout' => '1',
            'sender' => 'sales',
            'reply_to' => 'b@example.com',
        ] + self::MAIL);

        $mail = $this->builder->mails[0];
        $this->assertSame('<h1>Hi</h1>', $mail['vars']['body']);
        $this->assertSame(
            ['mageos_workflows_adhoc_shop', 'sales', 'b@example.com'],
            [$mail['template'], $mail['from'], $mail['reply_to']]
        );
        $this->assertSame(
            ['subject' => Email::MESSAGE, 'body' => Email::EMAIL_TEXT, 'body_html' => Email::HTML],
            $this->action()->getConfigFieldTypes()
        );
    }

    public function testStepsFromBeforeTheChoiceOfContentKeepWorking(): void
    {
        $this->execute(['to' => 'a@example.com', 'template_id' => '7'], 'run-1');
        $this->execute(self::MAIL, 'run-2');

        $this->assertSame(['7', 'mageos_workflows_adhoc'], array_column($this->builder->mails, 'template'));
        $this->assertFalse(isset($this->builder->mails[0]['vars']['body']));
    }

    public function testEveryRecipientGetsAnEmailOfTheirOwn(): void
    {
        $result = $this->execute(['to' => 'a@example.com, b@example.com;a@example.com '] + self::MAIL);

        $this->assertSame([['a@example.com'], ['b@example.com']], array_column($this->builder->mails, 'to'));
        $this->assertSame(2, $result->getOutput()['sent']);
    }

    public function testMarketingMailChecksTheAddressAgainOnRetry(): void
    {
        $newsletter = new FakeSubscriptions();
        $action = $this->action([], new AggregateProviderPool(['customer' => ['newsletter_status' => $newsletter]]));
        $config = ['subscribers_only' => true, 'to' => 'a@example.com,b@example.com'] + self::MAIL;
        $preview = $action->previewEmail($this->ctx(), $config);
        $this->assertStringContainsString('Unsubscribe', $preview['html']);
        $this->assertStringNotContainsString('shop.test/leave', $preview['html']);
        $action->execute($this->ctx('service'), self::MAIL);
        $this->assertSame([], $newsletter->lookups);
        $this->builder->mails = [];

        $this->builder->broken['a@example.com'] = new MailException(__('no connection'));
        $this->assertTrue($action->execute($this->ctx(), $config)->isRetryable());
        $this->assertSame([['a@example.com', 1], ['b@example.com', 1]], $newsletter->lookups);
        $this->assertSame([], $this->builder->mails);
        $this->builder->broken = [];
        $newsletter->links = [];
        $this->assertSame('skipped', $action->execute($this->ctx(), $config)->getStatus());
        $this->assertSame([], $this->builder->mails);

        $newsletter->links = ['a@example.com' => 'https://shop.test/leave?a=1&b=2', 'b@example.com' => ''];
        $result = $action->execute($this->ctx('new'), $config);
        $this->assertSame(['to' => 'a@example.com', 'subject' => 'Hi', 'sent' => 1], $result->getOutput());
        $this->assertCount(1, $this->builder->mails);
        $this->assertStringContainsString(
            'href="https://shop.test/leave?a=1&amp;b=2"',
            $this->builder->mails[0]['vars']['body']
        );
    }

    public function testMarketingMailUsesEachRecipientsOwnLinkAndSkipsMissingLinks(): void
    {
        $newsletter = new FakeSubscriptions();
        $newsletter->links = [
            'a@example.com' => 'https://shop.test/leave/a',
            'b@example.com' => 'https://shop.test/leave/b',
            'c@example.com' => '/missing-store',
        ];
        $action = $this->action([], new AggregateProviderPool(['customer' => ['newsletter_status' => $newsletter]]));
        $config = ['subscribers_only' => true, 'to' => implode(',', array_keys($newsletter->links))];
        $html = ['content' => 'html', 'subject' => 'Offer', 'body_html' => '<p>Hello</p>'];
        $result = $action->execute($this->ctx('html'), $config + $html);
        $this->assertSame(2, $result->getOutput()['sent']);
        $this->assertCount(2, $this->builder->mails);
        foreach (['a', 'b'] as $i => $name) {
            $mail = $this->builder->mails[$i];
            $this->assertSame([$name . '@example.com'], $mail['to']);
            $this->assertSame(
                '<p>Hello</p><p><a href="https://shop.test/leave/' . $name . '">Unsubscribe</a></p>',
                $mail['vars']['body']
            );
        }

        $this->builder->mails = [];
        $action->execute($this->ctx('template'), $config + ['template_id' => '7']);
        $this->assertSame(
            ['https://shop.test/leave/a', 'https://shop.test/leave/b'],
            array_column(array_column($this->builder->mails, 'vars'), 'unsubscribe_url')
        );
    }

    public function testMailAppsCanUnsubscribeTheReaderOfMarketingMail(): void
    {
        $newsletter = new FakeSubscriptions();
        $newsletter->links = ['a@example.com' => 'https://shop.test/leave/a', 'b@example.com' => 'http://shop.test/b'];
        $newsletter->oneClickLinks = ['a@example.com' => 'https://shop.test/click/a'];
        $action = $this->action([], new AggregateProviderPool(['customer' => ['newsletter_status' => $newsletter]]));
        $config = ['to' => 'a@example.com,b@example.com'] + self::MAIL;

        $action->execute($this->ctx(), ['subscribers_only' => true] + $config);
        $this->assertSame([
            [
                'List-Unsubscribe' => '<https://shop.test/click/a>',
                'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
            ],
            ['List-Unsubscribe' => '<http://shop.test/b>'],
        ], $this->sentHeaders());

        $this->builder->mails = [];
        $action->execute($this->ctx('service'), $config);
        $this->assertSame([[], []], $this->sentHeaders(), 'Only marketing mail has something to leave');
    }

    public function testMarketingMailGoesOutWithoutHeadersOnOlderMagento(): void
    {
        $this->builder->hasHeaders = false;
        $pool = new AggregateProviderPool(['customer' => ['newsletter_status' => new FakeSubscriptions()]]);
        $result = $this->action([], $pool)->execute($this->ctx(), ['subscribers_only' => true] + self::MAIL);

        $this->assertTrue($result->isSuccess());
        $this->assertCount(1, $this->builder->mails);
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function sentHeaders(): array
    {
        return array_map(
            static fn (FakeMessage $message): array => $message->headers,
            array_column($this->builder->mails, 'message')
        );
    }

    public function testMarketingMailCannotGoOutWithoutTheNewsletterPackage(): void
    {
        $config = ['subscribers_only' => true] + self::MAIL;
        $this->assertTrue($this->action()->execute($this->ctx(), $config)->isFailure());
        $this->assertTrue($this->action()->simulate($this->ctx(), $config)->isFailure());
        $this->assertSame([], $this->builder->mails);
    }

    public function testMistakesSendNothing(): void
    {
        $mistakes = [
            '"To" is empty' => ['to' => ' '],
            '"b" is not an email address' => ['to' => 'a@example.com, b'],
            '"c" is not an email address' => ['reply_to' => 'c'],
            '"Subject" is empty' => ['subject' => ''],
            '"Text" is empty' => ['body' => ''],
            '"HTML" is empty' => ['content' => 'html'],
            '"Email template" is empty' => ['content' => 'template'],
            '"Content" is empty' => ['content' => 'x'],
            'at most' => ['to' => implode(',', array_map(static fn (int $i) => "a$i@example.com", range(0, 100)))],
        ];
        foreach ($mistakes as $message => $config) {
            foreach (['execute', 'simulate'] as $method) {
                $result = $this->action()->$method($this->ctx(), $config + self::MAIL);
                $this->assertStringContainsString($message, (string)$result->getError());
                $this->assertFalse($result->isRetryable());
            }
        }
        $this->assertSame([], $this->builder->mails);
    }

    public function testNothingIsSentTwiceForOneStep(): void
    {
        $this->execute(self::MAIL);
        // remembered before the mail server gets it: a crash in between must not send it again
        $this->assertSame([1], $this->builder->remembered);

        $this->assertSame('skipped', $this->execute(self::MAIL)->getStatus());
        $this->assertTrue($this->execute(self::MAIL, 'another-run')->isSuccess());
        $this->assertCount(2, $this->builder->mails);
    }

    public function testARetryOnlySendsWhatIsMissing(): void
    {
        $config = ['to' => 'a@example.com,b@example.com'] + self::MAIL;
        $this->builder->broken['b@example.com'] = new MailException(__('no connection'));
        $this->assertTrue($this->execute($config)->isRetryable());

        $this->builder->broken = [];
        $this->assertTrue($this->execute($config)->isSuccess());
        $this->assertSame([['a@example.com'], ['b@example.com']], array_column($this->builder->mails, 'to'));
    }

    public function testOneRefusedAddressDoesNotKeepTheEmailFromTheOthers(): void
    {
        $this->builder->broken['a@example.com'] = new MailException(__('unknown user'));

        $result = $this->execute(['to' => 'a@example.com,b@example.com,c@example.com'] + self::MAIL);

        $this->assertSame([['b@example.com'], ['c@example.com']], array_column($this->builder->mails, 'to'));
        $this->assertSame('The email could not be sent to a@example.com: unknown user', $result->getError());
        $this->assertTrue($result->isRetryable());
    }

    public function testABrokenMailServerIsNotAskedForEveryAddress(): void
    {
        $addresses = array_map(static fn (int $i): string => "a$i@example.com", range(1, 9));
        $this->builder->broken = array_fill_keys($addresses, new MailException(__('no connection')));

        $this->execute(['to' => implode(',', $addresses)] + self::MAIL);

        $this->assertCount(3, $this->builder->remembered);
        $this->assertSame([], $this->guard->claimed);
    }

    public function testABrokenTemplateIsNotTriedAgain(): void
    {
        $this->builder->broken['a@example.com'] = new \RuntimeException('no template');

        $result = $this->execute(self::MAIL);

        $this->assertTrue($result->isFailure());
        $this->assertFalse($result->isRetryable());
    }

    public function testSwitchedOffEmailsAreReported(): void
    {
        $result = $this->action(['system/smtp/disable' => '1'])->execute($this->ctx(), self::MAIL);

        $this->assertStringContainsString('doesn\'t send emails', (string)$result->getError());
        $this->assertFalse($result->isRetryable());
        $this->assertSame([], $this->builder->mails);
    }

    public function testChangesFromTheAdminUseTheDefaultStoreView(): void
    {
        $this->execute(self::MAIL);

        $this->assertSame(1, $this->builder->mails[0]['store']);
    }

    public function testTheTestModeSendsNothing(): void
    {
        $result = $this->action()->simulate($this->ctx(), self::MAIL);

        $this->assertSame('Send the email "Hi" to a@example.com', $result->getOutput()['would']);
        $this->assertSame([], $this->builder->remembered);
        $this->assertSame([], $this->guard->claimed);

        $template = ['to' => 'a@example.com', 'content' => 'template', 'template_id' => '7'];
        $this->assertSame(
            'Send the email template "Welcome" to a@example.com',
            $this->action()->simulate($this->ctx(), $template)->getOutput()['would']
        );
    }

    /**
     * @param array<string, string> $config
     */
    private function execute(array $config, string $run = 'run'): ActionResultInterface
    {
        return $this->action()->execute($this->ctx($run), $config);
    }

    /**
     * @param array<string, string> $settings
     */
    public function testThePreviewIsTheEmailThatGoesOut(): void
    {
        $action = $this->action();
        $preview = $action->previewEmail($this->ctx(), ['with_layout' => '1'] + self::MAIL);

        $this->assertSame([], $this->builder->mails);
        $action->execute($this->ctx(), ['with_layout' => '1'] + self::MAIL);
        $sent = $this->builder->mails[0];
        $this->assertSame([
            'to' => 'a@example.com',
            'subject' => $sent['vars']['subject'],
            'html' => $sent['template'] . ':' . $sent['store'] . ':' . $sent['vars']['body'],
        ], $preview);
    }

    public function testAnUnfinishedEmailCanBeShownToo(): void
    {
        $preview = $this->action()->previewEmail($this->ctx(), ['subject' => 'Hi']);
        $this->assertSame(['', 'Hi'], [$preview['to'], $preview['subject']]);

        $message = '';
        try {
            $this->action()->previewEmail($this->ctx(), ['content' => 'template']);
        } catch (LocalizedException $e) {
            $message = $e->getMessage();
        }
        $this->assertSame('Choose an email template first.', $message);
    }

    private function action(array $settings = [], ?AggregateProviderPool $aggregates = null): Email
    {
        return new Email(
            $this->builder,
            $this->guard,
            new StubStores(),
            new StubScopeConfig($settings),
            new class extends TemplateRenderer {
                public function __construct()
                {
                }

                public function getName(string $templateId): string
                {
                    return ['7' => 'Welcome'][$templateId];
                }

                public function render(string $templateId, array $vars, int $storeId): array
                {
                    return ['subject' => $vars['subject'] ?? '', 'html' => "$templateId:$storeId:" . ($vars['body'] ?? '')];
                }
            },
            $aggregates
        );
    }

    private function ctx(string $run = 'run'): ExecutionContext
    {
        return new ExecutionContext(new WorkflowExecutionStub(uuid: $run, storeId: 0));
    }
}

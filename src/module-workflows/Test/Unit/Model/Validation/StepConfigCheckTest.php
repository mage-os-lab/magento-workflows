<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Validation;

use MageOS\Workflows\Api\ChecksConfigInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\ExtendedRetryInterface;
use MageOS\Workflows\Api\PreviewsEmailInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Editor\AdminNumbers;
use MageOS\Workflows\Model\Text\Parser;
use MageOS\Workflows\Model\Validation\Check\EmptyValueCheck;
use MageOS\Workflows\Model\Validation\Check\StepConfigCheck;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\Workflows\Model\Validation\ValidationSubject;
use MageOS\Workflows\Test\Unit\Stub\StubAction;
use MageOS\Workflows\Test\Unit\Stub\StubLocaleResolver;
use PHPUnit\Framework\TestCase;

class StepConfigCheckTest extends TestCase
{
    public function testAnAddressThatCanNotBeOneKeepsTheWorkflowFromGoingLive(): void
    {
        foreach ([
            'emma' => '"emma" is not an email address.',
            'anna@example.com; emma@' => '"emma@" is not an email address.',
            'anna@example.com, ben@example.com' => null,
            '{{ trigger.customer_email }}' => null,
            '{{ trigger.name | default: "a, b" }}@example.com, ben@example.com' => null,
            '{% if trigger.vip %}vip@example.com{% endif %}' => null,
            '' => null,
        ] as $address => $problem) {
            $this->assertSame(
                $problem === null ? [] : [['mail', 'to', $problem]],
                $this->check(['mail' => ['type' => 'action', 'action' => 'mail', 'config' => ['to' => $address]]]),
                $address
            );
        }
        $this->assertSame([['ask', 'notify_emails', '"boss" is not an email address.']], $this->check([
            'ask' => ['type' => 'approval', 'config' => ['title' => 'Ok?', 'timeout' => 'P1D',
                'notify_emails' => ['a@example.com', 'boss']]],
        ]));
    }

    public function testAStepNeedsItsRecordOrAField(): void
    {
        $stock = ['type' => 'action', 'action' => 'stock', 'config' => []];
        $message = [['stock', 'sku', 'Enter a product SKU.']];

        $this->assertSame($message, $this->check(['stock' => $stock]));
        $this->assertSame([], $this->check(['stock' => $stock], 'catalog_product'));
        $this->assertSame([], $this->check(['stock' => ['config' => ['sku' => '{{ steps.a.sku }}']] + $stock]));
        $this->assertSame([], $this->check([
            'loop' => ['type' => 'foreach', 'list' => 'trigger.items', 'body' => 'stock', 'next' => null],
            'stock' => $stock,
        ]), 'The items of a loop can be products');
    }

    public function testWaitingADayIsOnlyAvailableOutsideTheLoop(): void
    {
        $send = ['type' => 'action', 'action' => 'send', 'config' => ['retry_window' => 'day'], 'next' => null];
        $loop = ['type' => 'foreach', 'list' => 'trigger.items', 'body' => 'http', 'next' => null];
        self::assertSame([], $this->check(['http' => $send]));
        $errors = $this->check(['loop' => $loop, 'http' => $send]);
        self::assertCount(1, $errors);
        self::assertSame(['http', 'retry_window'], array_slice($errors[0], 0, 2));
        $send['config']['retry_window'] = 'standard';
        self::assertSame([], $this->check(['loop' => $loop, 'http' => $send]));
    }

    public function testAnActionCanCheckItsSettingsItself(): void
    {
        $this->assertSame(
            [['call', 'url', 'The address must start with https://.']],
            $this->check(['call' => ['type' => 'action', 'action' => 'call', 'config' => ['url' => 'http://x']]])
        );
    }

    public function testSaysWhichSettingNeedsANumber(): void
    {
        $problems = [
            ['price', 'price', '"Price" needs a number like 49.90, not "1.000,50".'],
            ['price', 'decimals', '"Decimals" needs a number like 12, not "two".'],
        ];
        foreach ([
            [['price' => '1.000,50', 'decimals' => 'two', 'note' => 'free', 'mode' => 'fixed'], $problems],
            [['price' => '1000.50', 'decimals' => '', 'mode' => 'fixed'], []],
            [['price' => '{{ trigger.price | times: 0.9 }}', 'mode' => 'fixed'], []],
            'The field is hidden' => [['price' => 'abc', 'mode' => 'none'], []],
        ] as $case => [$config, $expected]) {
            $steps = ['price' => ['type' => 'action', 'action' => 'price', 'config' => $config]];
            $this->assertSame($expected, $this->check($steps), (string) $case);
        }
    }

    public function testNothingIsWrongAsLongAsTheWorkflowIsOff(): void
    {
        $steps = ['mail' => ['type' => 'action', 'action' => 'mail', 'config' => ['to' => 'emma']]];
        $this->assertSame([], $this->check($steps, isEnabled: false));
    }

    public function testWarnsAboutANoteThatNobodyHasToWrite(): void
    {
        $ask = ['type' => 'approval', 'config' => ['title' => 'Ok?', 'timeout' => 'P1D'], 'on_rejected' => 'mail'];
        foreach ([
            'The reason: {{ steps.ask.note }}' => 1,
            '{% if steps.ask.note %}The reason: {{ steps.ask.note }}{% endif %}' => 0,
            'The reason: {{ steps.ask.note | default: "none" }}' => 0,
            '{{ steps.other.note }} {{ steps.ask.decided_by }}' => 0,
        ] as $text => $count) {
            $messages = (new EmptyValueCheck($this->pool(), new Parser()))->check($this->subject([
                'ask' => $ask,
                'mail' => ['type' => 'action', 'action' => 'mail', 'config' => ['to' => 'a@example.com', 'body' => $text]],
            ]), new ValidationContext());
            $this->assertCount($count, $messages, $text);
            if ($count === 1) {
                $this->assertSame(
                    ['warning', 'mail', 'body'],
                    [$messages[0]->getSeverity(), $messages[0]->getStepKey(), $messages[0]->getField()]
                );
            }
        }
    }

    public function testAfterARejectionThatNeedsANoteThereIsOne(): void
    {
        $mail = ['type' => 'action', 'action' => 'mail', 'config' => ['body' => 'Sorry. {{ steps.ask.note }}']];
        $count = fn (bool $isNeeded, ?string $approved): int => count(
            (new EmptyValueCheck($this->pool(), new Parser()))->check($this->subject([
                'ask' => ['type' => 'approval', 'on_rejected' => 'mail', 'on_approved' => $approved, 'on_timeout' => null,
                    'config' => ['title' => 'Ok?', 'timeout' => 'P1D', 'reject_needs_note' => $isNeeded]],
                'mail' => $mail,
            ]), new ValidationContext())
        );

        $this->assertSame(0, $count(true, null));
        $this->assertSame(1, $count(false, null));
        $this->assertSame(1, $count(true, 'mail'));
    }

    /**
     * "Your code:" and nothing behind it, for somebody who already got one
     */
    public function testWarnsAboutAnEmailWithoutACode(): void
    {
        $count = fn (string $oncePer, string $text, array $check = []): int => count(
            (new EmptyValueCheck($this->pool(), new Parser()))->check($this->subject([
                'coupon' => ['type' => 'action', 'action' => 'coupon', 'config' => ['once_per' => $oncePer],
                    'next' => $check === [] ? 'mail' : 'check'],
                'mail' => ['type' => 'action', 'action' => 'mail', 'config' => ['body' => $text]],
            ] + $check), new ValidationContext())
        );
        $code = 'Your code: {{ steps.coupon.coupon_code }}';
        $check = static fn (string $value): array => ['check' => [
            'type' => 'branch', 'on_true' => 'mail', 'on_false' => null,
            'conditions_serialized' => '{"conditions":[{"attribute":"' . $value . '","operator":"!empty"}]}',
        ]];

        $this->assertSame(1, $count('{{ trigger.email }}', $code));
        $this->assertSame(1, $count('{{ trigger.email }}', '{{ steps.coupon.cart_url | button: "Open my cart" }}'));
        $this->assertSame(1, $count('{{ trigger.email }}', $code, $check('trigger.email')));
        $this->assertSame(0, $count('{{ trigger.email }}', $code, $check('steps.coupon.coupon_code')));
        $this->assertSame(0, $count('{{ trigger.email }}', '{% if steps.coupon.coupon_code %}' . $code . '{% endif %}'));
        $this->assertSame(0, $count('', $code));
    }

    /**
     * @param array<string, array<string, mixed>> $steps
     * @return array<int, array{string, string, string}> step, field and message
     */
    private function check(array $steps, string $entityType = 'sales_order', bool $isEnabled = true): array
    {
        return array_map(
            static fn (ValidationMessage $message): array =>
                [$message->getStepKey(), $message->getField(), $message->getMessage()],
            (new StepConfigCheck($this->pool(), new AdminNumbers(new StubLocaleResolver())))->check(
                $this->subject($steps, $entityType, $isEnabled),
                new ValidationContext()
            )
        );
    }

    /**
     * @param array<string, array<string, mixed>> $steps
     */
    private function subject(array $steps, string $entityType = 'sales_order', bool $isEnabled = true): ValidationSubject
    {
        return new ValidationSubject(
            (string) json_encode(['schema' => 5, 'entry' => array_key_first($steps), 'steps' => $steps]),
            null,
            'event',
            'x',
            $entityType,
            null,
            $isEnabled
        );
    }

    private function pool(): ActionPool
    {
        $emails = ['name' => 'to', 'label' => 'To', 'type' => 'text', 'format' => 'emails'];
        $sku = ['name' => 'sku', 'label' => 'SKU', 'type' => 'text', 'record' => 'catalog_product',
            'without_record' => 'Enter a product SKU.'];

        return new ActionPool([
            'mail' => new class ('mail', 'Mail', configForm: [$emails]) extends StubAction implements PreviewsEmailInterface {
                public function previewEmail(ExecutionContextInterface $ctx, array $config): array
                {
                    return [];
                }
            },
            'stock' => new StubAction('stock', 'Stock', configForm: [$sku]),
            'price' => new StubAction('price', 'Price', configForm: [
                ['name' => 'price', 'label' => 'Price', 'type' => 'text', 'kind' => 'money',
                    'depends' => ['mode' => 'fixed']],
                ['name' => 'decimals', 'label' => 'Decimals', 'type' => 'integer'],
                ['name' => 'note', 'label' => 'Note', 'type' => 'text'],
            ]),
            'send' => new class ('send', 'Send') extends StubAction implements ExtendedRetryInterface {
            },
            'call' => new class ('call', 'Call') extends StubAction implements ChecksConfigInterface {
                public function findConfigProblems(array $config): array
                {
                    return ['url' => 'The address must start with https://.'];
                }
            },
        ]);
    }
}

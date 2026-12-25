<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Test\Unit\Action\Marketing;

use Magento\Framework\DataObject;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Phrase;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\SalesRule\Api\RuleRepositoryInterface;
use Magento\SalesRule\Model\CouponGenerator;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use MageOS\WorkflowsSales\Action\Marketing\GenerateCoupon;
use MageOS\WorkflowsSales\Model\Cart\CartLink;
use MageOS\WorkflowsSales\Model\Coupon\CouponRecipients;
use PHPUnit\Framework\TestCase;

class GenerateCouponTest extends TestCase
{
    private const RULE = ['rule_id' => 5, 'name' => 'Welcome', 'is_active' => true, 'use_auto_generation' => true];

    private object $generator;

    private CouponRecipients $recipients;

    public function setUp(): void
    {
        $this->generator = new class extends CouponGenerator {
            public array $calls = [];
            public ?\Throwable $throw = null;

            public function __construct()
            {
            }

            public function generateCodes(array $parameters)
            {
                $this->calls[] = $parameters;
                if ($this->throw !== null) {
                    throw $this->throw;
                }
                return ['ABC123'];
            }
        };
        $this->recipients = new class extends CouponRecipients {
            /** @var array<string, string> person => step */
            public array $claims = [];

            public function __construct()
            {
            }

            public function claim(int $workflowId, string $step, string $person): bool
            {
                $this->claims[$person] ??= $step;
                return !$this->has($workflowId, $step, $person);
            }

            public function release(int $workflowId, string $step, string $person): void
            {
                unset($this->claims[$person]);
            }

            public function has(int $workflowId, string $step, string $person): bool
            {
                return ($this->claims[$person] ?? $step) !== $step;
            }
        };
    }

    public function testEverybodyGetsOneCodeIfTheMerchantWantsThat(): void
    {
        $run = fn (string $uuid, string $method = 'execute') => $this->runAction(
            self::RULE,
            $method,
            'customer',
            'jane@example.com',
            $uuid
        );
        $this->generator->throw = new \RuntimeException('Lock wait timeout');
        $this->assertTrue($run('a')->isFailure());
        $this->assertSame([], $this->recipients->claims, 'There was no code, so the next run may try');

        $this->generator->throw = null;
        $this->assertSame('ABC123', $run('b')->getOutput()['coupon_code']);
        $this->assertSame('ABC123', $run('b')->getOutput()['coupon_code'], 'The queue delivered the step again');
        foreach (['execute', 'simulate'] as $method) {
            $result = $run('c', $method);
            $this->assertSame('skipped', $result->getStatus());
            $this->assertStringContainsString('jane@example.com already got a code', $result->getOutput()['reason']);
        }
        $this->assertSame('ABC123', $this->runAction(self::RULE)->getOutput()['coupon_code'], 'Nobody asked for it');
    }

    /**
     * The editor offers email addresses first for such a field, and checks what somebody types
     */
    public function testOnlyOneCodePerPersonAsksForAnAddress(): void
    {
        $action = (new \ReflectionClass(GenerateCoupon::class))->newInstanceWithoutConstructor();

        $this->assertSame('emails', array_column($action->getConfigForm(), 'format', 'name')['once_per']);
    }

    public function testNobodyGetsASecondCodeInALoop(): void
    {
        $run = fn (string $uuid, int $item, string $person): string => $this->runAction(
            self::RULE,
            'execute',
            'customer',
            $person,
            $uuid,
            $item
        )->getStatus();

        $this->assertSame('success', $run('a', 0, 'jane@example.com'));
        $this->assertSame('success', $run('a', 0, 'jane@example.com'), 'The same item may try again');
        $this->assertSame('skipped', $run('a', 1, 'jane@example.com'));
        $this->assertSame('success', $run('a', 1, 'joe@example.com'));
    }

    public function testCreatesOneCode(): void
    {
        foreach ([null, '2026-12-24', '2027-01-01'] as $lastDay) {
            $result = $this->runAction(['to_date' => $lastDay] + self::RULE);
            $this->assertSame(
                ['coupon_code' => 'ABC123', 'cart_url' => 'store 3, cart 0, code ABC123', 'rule_id' => 5],
                $result->getOutput()
            );
        }
        $this->assertSame(1, $this->generator->calls[0]['qty']);
        $this->assertSame(5, $this->generator->calls[0]['rule_id']);
    }

    public function testTheLinkOpensTheCartTheWorkflowIsAbout(): void
    {
        $url = fn (string $type): string => $this->runAction(self::RULE, 'execute', $type)->getOutput()['cart_url'];
        $this->assertSame('store 3, cart 42, code ABC123', $url('quote'));
        $this->assertSame('store 3, cart 0, code ABC123', $url('customer'), 'The number of a customer is no cart');
    }

    public function testRulesNobodyCanRedeemAreRefused(): void
    {
        $rules = [
            'switched off' => ['is_active' => false] + self::RULE,
            'ended on' => ['to_date' => '2026-12-23'] + self::RULE,
            'generated codes' => ['use_auto_generation' => false] + self::RULE,
            'exist anymore' => null,
        ];
        foreach ($rules as $message => $rule) {
            foreach (['execute', 'simulate'] as $method) {
                $result = $this->runAction($rule, $method);
                $this->assertTrue($result->isFailure());
                $this->assertFalse($result->isRetryable());
                $this->assertStringContainsString($message, (string)$result->getError());
            }
        }
        $this->assertSame([], $this->generator->calls);
    }

    public function testOnlyTechnicalProblemsAreRetried(): void
    {
        $this->generator->throw = new \RuntimeException('Lock wait timeout');
        $this->assertTrue($this->runAction(self::RULE)->isRetryable());

        $this->generator->throw = new LocalizedException(new Phrase('Too many codes'));
        $this->assertFalse($this->runAction(self::RULE)->isRetryable());
    }

    public function testATestRunGetsAPlaceholderCode(): void
    {
        $output = $this->runAction(self::RULE, 'simulate', 'quote')->getOutput();
        $this->assertSame('[New coupon code]', $output['coupon_code']);
        $this->assertSame('store 3, cart 42, code ', $output['cart_url']);
        $this->assertSame([], $this->generator->calls);
    }

    private function runAction(
        ?array $rule,
        string $method = 'execute',
        string $entityType = 'customer',
        string $person = '',
        string $uuid = 'first-run',
        ?int $item = null
    )
    {
        $rules = new class ($rule) implements RuleRepositoryInterface {
            public function __construct(private readonly ?array $rule)
            {
            }

            public function getById($ruleId)
            {
                return $this->rule === null
                    ? throw NoSuchEntityException::singleField('rule_id', $ruleId)
                    : new DataObject($this->rule);
            }

            public function getList($searchCriteria)
            {
                throw new \BadMethodCallException(__METHOD__);
            }

            public function save($rule)
            {
                throw new \BadMethodCallException(__METHOD__);
            }

            public function deleteById($ruleId)
            {
                throw new \BadMethodCallException(__METHOD__);
            }
        };
        $cartLink = new class extends CartLink {
            public function __construct()
            {
            }

            public function getUrl(int $storeId, int $quoteId, string $couponCode = ''): string
            {
                return "store $storeId, cart $quoteId, code $couponCode";
            }
        };
        $run = new WorkflowExecutionStub(uuid: $uuid, entityId: 42, storeId: 3);
        $context = new ExecutionContext($run, [], [], ['entity_type' => $entityType]);
        if ($item !== null) {
            $context->enterItem($item, []);
        }
        $action = new GenerateCoupon($rules, $this->generator, $this->timezone(), $cartLink, $this->recipients);

        return $action->$method($context, ['rule_id' => '5', 'once_per' => $person]);
    }

    private function timezone(): TimezoneInterface
    {
        return new class implements TimezoneInterface {
            public function date($date = null, $locale = null, $useTimezone = true, $includeTime = true)
            {
                return new \DateTime('2026-12-24 12:00:00');
            }

            public function getConfigTimezone($scopeType = null, $scopeCode = null): string { throw new \BadMethodCallException(__METHOD__); }
            public function getDefaultTimezonePath() { throw new \BadMethodCallException(__METHOD__); }
            public function getDefaultTimezone() { throw new \BadMethodCallException(__METHOD__); }
            public function getDateFormat($type = \IntlDateFormatter::SHORT) { throw new \BadMethodCallException(__METHOD__); }
            public function getDateFormatWithLongYear() { throw new \BadMethodCallException(__METHOD__); }
            public function getTimeFormat($type = null) { throw new \BadMethodCallException(__METHOD__); }
            public function getDateTimeFormat($type) { throw new \BadMethodCallException(__METHOD__); }
            public function scopeDate($scope = null, $date = null, $includeTime = false) { throw new \BadMethodCallException(__METHOD__); }
            public function scopeTimeStamp($scope = null) { throw new \BadMethodCallException(__METHOD__); }
            public function formatDate($date = null, $format = \IntlDateFormatter::SHORT, $showTime = false) { throw new \BadMethodCallException(__METHOD__); }
            public function isScopeDateInInterval($scope, $dateFrom = null, $dateTo = null) { throw new \BadMethodCallException(__METHOD__); }
            public function formatDateTime($date, $dateType = \IntlDateFormatter::SHORT, $timeType = \IntlDateFormatter::SHORT, $locale = null, $timezone = null, $pattern = null) { throw new \BadMethodCallException(__METHOD__); }
            public function convertConfigTimeToUtc($date, $format = 'Y-m-d H:i:s') { throw new \BadMethodCallException(__METHOD__); }
        };
    }
}

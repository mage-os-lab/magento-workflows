<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsGiftCard\Test\Unit\Action\GiftCard;

use Magento\Framework\Exception\LocalizedException;
use MageOS\GiftCard\Model\AdminCards;
use MageOS\GiftCard\Model\GiftCards;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Test\Unit\Stub\FakeDailyLimit;
use MageOS\Workflows\Test\Unit\Stub\StubScopeConfig;
use MageOS\Workflows\Test\Unit\Stub\StubStoreManager;
use MageOS\Workflows\Test\Unit\Stub\StubTimezone;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use MageOS\WorkflowsGiftCard\Action\GiftCard\Issue;
use MageOS\WorkflowsGiftCard\Test\Unit\Stub\FakeGiftCardData;
use MageOS\Workflows\Test\Unit\Stub\FakeOnceGuard;
use PHPUnit\Framework\TestCase;

class IssueTest extends TestCase
{
    private const CONFIG = ['amount' => '25', 'recipient_email' => 'jane@example.com'];

    /** @var \ArrayObject<int, mixed[]> the cards that were created */
    private \ArrayObject $created;
    private ?\Exception $problem = null;
    private string|int $maxAmount = '100';
    private ?string $dailyAmount = '1000';
    private FakeOnceGuard $onceGuard;
    private FakeDailyLimit $dailyLimit;

    public function setUp(): void
    {
        $this->created = new \ArrayObject();
        $this->onceGuard = new FakeOnceGuard();
        $this->dailyLimit = new FakeDailyLimit();
    }

    private function issue(array $config, string $method = 'execute'): ActionResultInterface
    {
        $giftCards = new class ($this->created, $this->problem) extends GiftCards {
            public function __construct(private readonly \ArrayObject $created, private readonly ?\Exception $problem)
            {
            }

            public function create(
                float $balance,
                array $card = [],
                ?string $orderNumber = null,
                ?string $adminUser = null
            ): string {
                if ($this->problem !== null) {
                    throw $this->problem;
                }
                $this->created->append([$balance, $card, $adminUser]);
                return FakeGiftCardData::CODE;
            }
        };
        $adminCards = new class () extends AdminCards {
            public function __construct()
            {
            }

            public function build(array $fields, int $storeId): array
            {
                if (str_contains((string) $fields['message'], 'www.')) {
                    throw new LocalizedException(__('Links are not allowed.'));
                }
                return [round((float) $fields['balance'], 2), ['store_id' => $storeId] + array_filter($fields)];
            }
        };
        $context = new ExecutionContext(
            new WorkflowExecutionStub('u', 42, 3),
            [],
            [],
            ['id' => 1, 'name' => 'Thank you for a large order from our best customers']
        );
        return (new Issue(
            $giftCards,
            $adminCards,
            new FakeGiftCardData(),
            $this->onceGuard,
            new StubScopeConfig([
                'mageos_giftcard/workflows/max_amount' => $this->maxAmount,
                'mageos_giftcard/workflows/daily_amount' => $this->dailyAmount,
            ]),
            new StubStoreManager(),
            new StubTimezone(),
            $this->dailyLimit
        ))->$method($context, $config);
    }

    public function testIssuesACardOnceAndKeepsTheCodeSecret(): void
    {
        $result = $this->issue(self::CONFIG + ['recipient_name' => 'Jane', 'valid_days' => '30']);

        $this->assertSame(
            ['gift_card_id' => 5, 'code_end' => '7F3A', 'amount' => 25.0, 'recipient_email' => 'jane@example.com'],
            $result->getOutput()
        );
        [$balance, $card, $user] = $this->created[0];
        $this->assertSame(25.0, $balance);
        $this->assertSame(3, $card['store_id']);
        $this->assertSame('Jane', $card['recipient_name']);
        $this->assertSame(1, preg_match('/^\d{4}-\d\d-\d\d$/', $card['expires_date']));
        $this->assertSame(40, mb_strlen($user));

        $this->assertSame(ActionResultInterface::STATUS_SKIPPED, $this->issue(self::CONFIG)->getStatus());
        $this->assertCount(1, $this->created);
    }

    public function testStaysBelowTheLimitOfTheShop(): void
    {
        $this->assertTrue($this->issue(['amount' => '100.01'] + self::CONFIG)->isFailure());
        $this->maxAmount = '0';
        $this->assertTrue($this->issue(['amount' => '0.01'] + self::CONFIG)->isFailure());
        $this->assertCount(0, $this->created);

        $this->maxAmount = '100';
        $this->assertTrue($this->issue(['amount' => '100'] + self::CONFIG)->isSuccess());
    }

    public function testStopsAtTheAmountPerDay(): void
    {
        $this->dailyLimit->used['gift_card'] = 980.0;
        $result = $this->issue(self::CONFIG);

        $this->assertTrue($result->isFailure() && !$result->isRetryable());
        $this->assertStringContainsString('With 25.00 more', $result->getError());
        $this->assertCount(0, $this->created);

        $this->assertTrue($this->issue(['amount' => '20'] + self::CONFIG)->isSuccess(), 'the rest still fits');
        $this->assertSame(1000.0, $this->dailyLimit->used['gift_card']);
        foreach (['', null] as $noLimit) {
            $this->dailyAmount = $noLimit;
            $this->onceGuard = new FakeOnceGuard();
            $this->assertTrue($this->issue(self::CONFIG)->isSuccess());
        }
    }

    public function testRefusesWrongSettings(): void
    {
        foreach ([
            ['amount' => ''], ['amount' => 'ten'], ['amount' => '-5'], ['amount' => '0.001'],
            ['recipient_email' => ''], ['valid_days' => '0'], ['valid_days' => 'a year'], ['valid_days' => '7.5'],
            ['valid_days' => '999999999999'], ['message' => 'See www.example.com'],
        ] as $wrong) {
            $result = $this->issue($wrong + self::CONFIG);
            $this->assertTrue($result->isFailure(), (string) json_encode($wrong));
            $this->assertFalse($result->isRetryable());
        }
        $this->assertCount(0, $this->created);
    }

    public function testADatabaseErrorIsTriedAgainWithoutShowingTheQuery(): void
    {
        $this->problem = new \RuntimeException('INSERT ... ' . FakeGiftCardData::CODE);
        $result = $this->issue(self::CONFIG);

        $this->assertTrue($result->isRetryable());
        $this->assertFalse(str_contains((string) $result->getError(), FakeGiftCardData::CODE));
    }

    public function testATestRunCreatesNothing(): void
    {
        $this->assertSame(
            'Issue a gift card over 25.00 EUR to jane@example.com',
            $this->issue(self::CONFIG, 'simulate')->getOutput()['would']
        );
        $this->assertCount(0, $this->created);
    }
}

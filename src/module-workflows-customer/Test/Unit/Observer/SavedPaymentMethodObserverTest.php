<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Test\Unit\Observer;

use Magento\Framework\Event;
use Magento\Framework\Event\Observer;
use Magento\Vault\Model\PaymentToken;
use MageOS\WorkflowsCustomer\Observer\SavedPaymentMethodObserver;
use MageOS\WorkflowsCustomer\Test\Unit\Stub\FakeCustomerRegistry;
use MageOS\WorkflowsScheduler\Test\Unit\Stub\FakeResourceConnection;
use MageOS\WorkflowsTriggersCore\Test\Unit\Stub\RecordingEventPublisher;
use PHPUnit\Framework\TestCase;

class SavedPaymentMethodObserverTest extends TestCase
{
    private const CARD = [
        'customer_id' => '7',
        'payment_method_code' => 'braintree',
        'type' => 'card',
        'details' => '{"type":"VI","maskedCC":"1111","expirationDate":"12/2029"}',
        'expires_at' => '2030-01-01 00:00:00',
        'gateway_token' => 'secret',
        'is_active' => '1',
        'is_visible' => '1',
    ];

    /**
     * @param array<string, mixed> $stored row before the save, empty for a new one
     * @param array<string, mixed> $changes
     * @return array<int, array{event: string, data: array<string, mixed>}>
     */
    private function save(array $stored, array $changes = []): array
    {
        $connection = new class ($stored) {
            public function __construct(private readonly array $row)
            {
            }

            public function __call(string $name, array $arguments): self
            {
                return $this;
            }

            public function fetchRow(): array|false
            {
                return $this->row ?: false;
            }
        };
        $token = new class (['entity_id' => $stored === [] ? null : '4'] + $changes + self::CARD) extends PaymentToken {
            public function __construct(private readonly array $values)
            {
            }

            public function __call($method, $arguments)
            {
                $key = strtolower(ltrim(preg_replace('/[A-Z]/', '_$0', substr($method, 3)), '_'));
                return $this->values[$key === 'token_details' ? 'details' : $key] ?? null;
            }

            public function getId()
            {
                return $this->values['entity_id'];
            }

            public function getData($key = '', $index = null)
            {
                return $this->values[$key] ?? null;
            }
        };
        $publisher = new RecordingEventPublisher();
        $observer = new SavedPaymentMethodObserver(
            $publisher,
            new FakeResourceConnection($connection),
            new FakeCustomerRegistry()
        );
        foreach (['vault_payment_token_save_before', 'vault_payment_token_save_after'] as $name) {
            $event = new Event(['data_object' => $token]);
            $event->setName($name);
            $observer->execute(new Observer(['event' => $event]));
        }
        return $publisher->published;
    }

    public function testNewCardIsAddedWithoutItsToken(): void
    {
        $this->assertSame([[
            'event' => 'customer.payment_method.added',
            'data' => [
                'entity_id' => 7,
                'payment_method_code' => 'braintree',
                'payment_method_type' => 'card',
                'card_type' => 'VI',
                'card_last_digits' => '1111',
                'expires_at' => '2030-01-01 00:00:00',
                'store_id' => 3,
            ],
        ]], $this->save([]));
    }

    public function testRealChangesOnly(): void
    {
        $this->assertSame([], $this->save(self::CARD));
        $changed = $this->save(self::CARD, ['expires_at' => '2031-01-01 00:00:00']);
        $this->assertSame(['customer.payment_method.changed'], array_column($changed, 'event'));
    }

    public function testDeactivatingRemovesAndSavingAgainAdds(): void
    {
        $removed = $this->save(self::CARD, ['is_active' => false, 'is_visible' => false]);
        $this->assertSame(['customer.payment_method.removed'], array_column($removed, 'event'));

        $added = $this->save(['is_active' => '0'] + self::CARD);
        $this->assertSame(['customer.payment_method.added'], array_column($added, 'event'));
    }

    public function testHiddenAndGuestCardsAreIgnored(): void
    {
        $this->assertSame([], $this->save([], ['is_visible' => false]));
        $this->assertSame([], $this->save([], ['customer_id' => null]));
    }
}

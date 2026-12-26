<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsGiftCard\Test\Unit\Model;

use Magento\Framework\App\ResourceConnection;
use MageOS\Workflows\Test\Unit\Stub\StubScopeConfig;
use MageOS\WorkflowsGiftCard\Model\GiftCardData;
use PHPUnit\Framework\TestCase;

class GiftCardDataTest extends TestCase
{
    /** @var \stdClass the columns that were read, by table */
    private \stdClass $read;

    public function setUp(): void
    {
        $this->read = new \stdClass();
    }

    private function getCard(array $row): ?array
    {
        $database = new class ($this->read, $row) extends ResourceConnection {
            public function __construct(private readonly \stdClass $read, private readonly array $row)
            {
            }

            public function getTableName($modelEntity, $connectionName = self::DEFAULT_CONNECTION)
            {
                return (string) $modelEntity;
            }

            public function getConnection($resourceName = self::DEFAULT_CONNECTION)
            {
                return new class ($this->read, $this->row) {
                    public function __construct(private readonly \stdClass $read, private readonly array $row)
                    {
                    }

                    public function select(): self
                    {
                        return $this;
                    }

                    public function from(array $table, array $columns): self
                    {
                        $this->read->{reset($table)} = $columns;
                        return $this;
                    }

                    public function joinLeft(array $table, string $condition, array $columns = []): self
                    {
                        return $this->from($table, $columns);
                    }

                    public function where(string $condition, mixed $value): self
                    {
                        return $this;
                    }

                    public function fetchRow(object $select): array
                    {
                        return $this->row;
                    }
                };
            }
        };
        return (new GiftCardData($database, new StubScopeConfig(['currency/options/base' => 'EUR'])))->getCard(5);
    }

    public function testNeverReadsTheWholeCode(): void
    {
        $this->getCard(['store_id' => '1']);

        $columns = $this->read->mageos_giftcard;
        $this->assertFalse(in_array('code', $columns, true) || in_array('*', $columns, true));
        $this->assertSame('RIGHT(main.code, 4)', (string) $columns['code_end']);
    }

    /**
     * Magento refuses to work with a store view that is gone, and the run would fail
     */
    public function testForgetsADeletedStoreView(): void
    {
        $card = $this->getCard(['code_end' => '7F3A', 'store_id' => null]);

        $this->assertSame(['store_id'], $this->read->store, 'Taken from the store view, not from the card');
        $this->assertFalse(in_array('store_id', $this->read->mageos_giftcard, true));
        $this->assertSame(0, $card['store_id']);
        $this->assertSame('EUR', $card['currency']);
    }
}

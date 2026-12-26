<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsGiftCard\Model;

use Magento\Directory\Model\Currency;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Sql\Expression;
use Magento\Store\Model\ScopeInterface;

/**
 * What workflows see of a gift card. The code is money, so only its last four
 * characters leave the database, the same part the admin shows to everyone.
 */
class GiftCardData
{
    public const ENTITY_TYPE = 'gift_card';

    /** SQL expressions for a card called "main" */
    public const CODE_END = 'RIGHT(main.code, 4)';
    public const STATUS = "(CASE WHEN main.is_active = 0 THEN 'disabled'"
        . " WHEN main.expires_at <= UTC_TIMESTAMP() THEN 'expired'"
        . " WHEN main.balance <= 0 THEN 'used_up' ELSE 'active' END)";

    /**
     * Who the card belongs to. The address on the order of an account is left
     * out, as in the module, because it stays there after the account is deleted.
     */
    public const HOLDER_EMAIL = 'COALESCE(main.recipient_email, owner.email,'
        . ' IF(bought_in.customer_is_guest = 1, bought_in.customer_email, NULL))';

    public const JOINS = [
        'owner' => ['customer_entity', 'owner.entity_id = main.customer_id'],
        'bought_in' => ['sales_order', 'bought_in.entity_id = main.order_id'],
    ];

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly ScopeConfigInterface $scopeConfig
    ) {
    }

    /**
     * @param int $cardId
     * @return mixed[]|null
     */
    public function getCard(int $cardId): ?array
    {
        $select = $this->resourceConnection->getConnection()->select()->from(
            ['main' => $this->resourceConnection->getTableName('mageos_giftcard')],
            [
                'entity_id' => 'giftcard_id',
                'code_end' => new Expression(self::CODE_END),
                'balance',
                'initial_balance',
                'status' => new Expression(self::STATUS),
                'holder_email' => new Expression(self::HOLDER_EMAIL),
                'recipient_name',
                'recipient_email',
                'sender_name',
                'order_id',
                'customer_id',
                'created_at',
                'sent_at',
                'expires_at',
            ]
        )->joinLeft(
            // Cards keep the number of a store view that was deleted
            ['store' => $this->resourceConnection->getTableName('store')],
            'store.store_id = main.store_id',
            ['store_id']
        )->where('main.giftcard_id = ?', $cardId);
        foreach (self::JOINS as $alias => [$table, $condition]) {
            $columns = $alias === 'bought_in' ? ['order_number' => 'increment_id'] : [];
            $select->joinLeft([$alias => $this->resourceConnection->getTableName($table)], $condition, $columns);
        }
        $card = $this->resourceConnection->getConnection()->fetchRow($select);
        if (!$card) {
            return null;
        }
        $card['entity_id'] = $cardId;
        $card['store_id'] = (int) $card['store_id'];
        $card['currency'] = $this->getCurrency($card['store_id']);
        return $card;
    }

    /**
     * The module stores all amounts in this currency
     */
    public function getCurrency(int $storeId): string
    {
        return (string) $this->scopeConfig->getValue(
            Currency::XML_PATH_CURRENCY_BASE,
            ScopeInterface::SCOPE_STORE,
            $storeId ?: null
        );
    }

    public function findId(string $code): ?int
    {
        $connection = $this->resourceConnection->getConnection();
        try {
            $cardId = $connection->fetchOne(
                $connection->select()
                    ->from($this->resourceConnection->getTableName('mageos_giftcard'), ['giftcard_id'])
                    ->where('code = ?', $code)
            );
        } catch (\Exception) {
            // The message of a database error contains the query, and with it the code
            throw new \RuntimeException('The database did not answer when a gift card was looked up.');
        }
        return $cardId ? (int) $cardId : null;
    }

    /**
     * What an order took from the card
     */
    public function getUsedAmount(int $cardId, string $orderNumber): float
    {
        $connection = $this->resourceConnection->getConnection();

        return -(float) $connection->fetchOne(
            $connection->select()
                ->from(
                    $this->resourceConnection->getTableName('mageos_giftcard_history'),
                    [new Expression('SUM(amount)')]
                )
                ->where('giftcard_id = ?', $cardId)
                ->where('order_increment_id = ?', $orderNumber)
                ->where('action = ?', 'used')
        );
    }
}

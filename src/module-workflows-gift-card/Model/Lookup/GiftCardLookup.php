<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsGiftCard\Model\Lookup;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use MageOS\Workflows\Model\Lookup\AbstractTableLookup;
use MageOS\Workflows\Model\Text\ShopFormats;
use MageOS\WorkflowsGiftCard\Model\GiftCardData;

/**
 * Gift cards by the end of their code or the email of the recipient
 */
class GiftCardLookup extends AbstractTableLookup
{
    public function __construct(
        ResourceConnection $resourceConnection,
        private readonly ShopFormats $formats
    ) {
        parent::__construct($resourceConnection);
    }

    protected function getSelect(): Select
    {
        return $this->getConnection()->select()->from(
            ['main' => $this->resourceConnection->getTableName('mageos_giftcard')],
            [
                'giftcard_id',
                'code_end' => new \Zend_Db_Expr(GiftCardData::CODE_END),
                'balance',
                'recipient_email',
            ]
        );
    }

    protected function getIdField(): string
    {
        return 'giftcard_id';
    }

    protected function filter(Select $select, string $query): void
    {
        $select->where('main.recipient_email LIKE ?', $this->startsWith($query))
            ->orWhere(GiftCardData::CODE_END . ' = ?', ltrim($query, '.…'));
    }

    protected function getLabel(array $row): string
    {
        return implode(', ', array_filter([
            '…' . $row['code_end'],
            $this->formats->get(0)->formatMoney((string) $row['balance'], null),
            (string) $row['recipient_email'],
        ]));
    }
}

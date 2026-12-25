<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsNewsletter\Plugin;

use Magento\Framework\App\ResourceConnection;
use Magento\Newsletter\Model\Subscriber;
use MageOS\Workflows\Model\Search\Field;
use MageOS\WorkflowsCustomer\Model\Search\CustomerSource;
use MageOS\WorkflowsNewsletter\Model\UnsubscribeLink;

/**
 * "Get Customers" can look for those who get the newsletter, and each of them has {{ item.unsubscribe_url }}
 */
class AddNewsletterToSearch
{
    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly UnsubscribeLink $unsubscribeLink
    ) {
    }

    /**
     * @param CustomerSource $subject
     * @param array<string, Field> $fields
     * @return array<string, Field>
     */
    public function afterGetFields(CustomerSource $subject, array $fields): array
    {
        $isSubscribed = 'EXISTS (SELECT 1 FROM ' . $this->resourceConnection->getTableName('newsletter_subscriber')
            . ' AS news JOIN ' . $this->resourceConnection->getTableName('store')
            . ' AS news_store ON news_store.store_id = news.store_id WHERE news_store.website_id = main.website_id'
            . ' AND news.subscriber_status = ' . Subscriber::STATUS_SUBSCRIBED . ' AND %s)';
        $fields['is_newsletter_subscribed'] = Field::boolean(
            (string) __('Is Newsletter Subscribed'),
            '(' . sprintf($isSubscribed, 'news.customer_id = main.entity_id') . ' OR '
                . sprintf($isSubscribed, 'news.customer_id = 0 AND news.subscriber_email = main.email') . ')'
        );
        $fields[UnsubscribeLink::FIELD] = Field::text((string) __('Unsubscribe link'), '')->addedLater()->onlyResult();

        return $fields;
    }

    /**
     * @param CustomerSource $subject
     * @param array<int, array<string, mixed>> $records by ID
     * @return array<int, array<string, mixed>>
     */
    public function afterComplete(CustomerSource $subject, array $records): array
    {
        foreach ($this->unsubscribeLink->getOfCustomers($records) as $id => $link) {
            $records[$id][UnsubscribeLink::FIELD] = $link;
        }
        return $records;
    }
}

<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Controller\Adminhtml\Data;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Controller\Result\Json;
use MageOS\Workflows\Model\Search\RecordSearch;
use MageOS\Workflows\Model\Search\SearchConditionMeta;
use MageOS\WorkflowsAdminUi\Controller\Adminhtml\AbstractJsonAction;
use Psr\Log\LoggerInterface;

/**
 * How many records a "Get data" step would find right now.
 *
 * GET|POST ?entity=data.find_orders&conditions=<tree>[&website_ids[]=1][&limit=10]
 *   => {count: 12, more: false, message: null, warning: "12 match, only 10 are used."}
 *   "more" means more than "count". "limit" is the maximum of the step.
 *   With variables in the conditions "count" is null and "message" says why.
 */
class MatchCount extends AbstractJsonAction implements HttpGetActionInterface, HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::dry_run';

    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        private readonly SearchConditionMeta $searchConditionMeta,
        private readonly RecordSearch $search
    ) {
        parent::__construct($context, $logger);
    }

    protected function respond(): array|Json
    {
        $this->releaseSession();
        $entity = (string) $this->getStringParam('entity');
        $conditions = (string) $this->getStringParam('conditions');
        $websiteIds = array_filter(array_map('intval', (array) $this->getRequest()->getParam('website_ids', [])));

        $source = $this->searchConditionMeta->getSource($entity);
        if ($source === null || !$source->isAvailable()) {
            return $this->failure(400, __('There is nothing to search for "%1".', $entity));
        }
        if (!$this->search->isAllowed($source)) {
            return $this->failure(403, __('You don\'t have the permission to see these records.'));
        }
        $problem = $this->search->getProblem($source, $conditions);
        if ($problem !== null) {
            return $this->failure(400, $problem);
        }
        if (str_contains($conditions, '{{') || str_contains($conditions, '{%')) {
            return ['count' => null, 'more' => false, 'warning' => null, 'message' => (string) __(
                'These conditions use details of what starts the workflow, so the number is different each time.'
            )];
        }
        $count = $this->search->count($source, $conditions, $websiteIds);
        $isMore = $count > RecordSearch::MAX_COUNT;
        $count = min($count, RecordSearch::MAX_COUNT);
        $limit = $this->getIntParam('limit');

        return [
            'count' => $count,
            'more' => $isMore,
            'message' => null,
            // "At most" stands further down in the form, and 10 of 200 customers are easily overlooked
            'warning' => $limit > 0 && $count > $limit
                ? (string) __('%1 match, only %2 are used.', $count . ($isMore ? '+' : ''), $limit)
                : null,
        ];
    }
}

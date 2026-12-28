<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Ui\Component\Listing\Column;

use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Ui\Component\Listing\Columns\Column;
use MageOS\Workflows\Model\Lifecycle\Author;
use MageOS\WorkflowsApprovals\Api\Data\ApprovalInterface;
use MageOS\WorkflowsApprovals\Model\Assignee;

/**
 * Who may decide, and who did it, when and with which note
 */
class ApprovalDecider extends Column
{
    /**
     * @param array<string, mixed> $components
     * @param array<string, mixed> $data
     */
    public function __construct(
        ContextInterface $context,
        UiComponentFactory $uiComponentFactory,
        private readonly Assignee $assignee,
        private readonly TimezoneInterface $timezone,
        array $components = [],
        array $data = []
    ) {
        parent::__construct($context, $uiComponentFactory, $components, $data);
    }

    /**
     * @inheritDoc
     *
     * @param array<string, mixed> $dataSource
     * @return array<string, mixed>
     */
    public function prepareDataSource(array $dataSource): array
    {
        foreach ($dataSource['data']['items'] ?? [] as $key => $item) {
            $isDecided = (string) $item[ApprovalInterface::DECIDED_BY_TYPE] !== '';
            $dataSource['data']['items'][$key] = [
                $this->getData('name') => $this->assignee->getName(
                    $item['assignee_role'],
                    $item['assignee_user'],
                    (int) $item['assignee_user_id']
                ) ?? (string) __('Everyone with the permission'),
                'decided_by' => $isDecided ? $this->getDecider($item) : '',
                'decided_at_text' => $isDecided ? $this->timezone->formatDateTime(
                    new \DateTime((string) $item[ApprovalInterface::DECIDED_AT], new \DateTimeZone('UTC')),
                    \IntlDateFormatter::MEDIUM,
                    \IntlDateFormatter::SHORT
                ) : '',
                'notes' => implode("\n", array_filter([
                    (string) $item[ApprovalInterface::INTERNAL_NOTE],
                    (string) $item[ApprovalInterface::DECISION_NOTE],
                ])),
            ] + $item;
        }
        return $dataSource;
    }

    /**
     * @param array<string, string|null> $item
     */
    private function getDecider(array $item): string
    {
        return $item[ApprovalInterface::DECIDED_BY_TYPE] === ApprovalInterface::DECIDER_ADMIN
            ? $item['decided_by'] ?? (string) __('User %1', $item[ApprovalInterface::DECIDED_BY_ID])
            : (string) Author::getLabel(Author::API);
    }
}

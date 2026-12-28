<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Ui\Component\Listing\Column;

use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use Magento\Ui\Component\Listing\Columns\Column;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Model\Lifecycle\Author;
use MageOS\Workflows\Model\Trigger\TriggerRegistry;

/**
 * Who or what started a run
 */
class ExecutionOrigin extends Column
{
    /**
     * @param array<string, mixed> $components
     * @param array<string, mixed> $data
     */
    public function __construct(
        ContextInterface $context,
        UiComponentFactory $uiComponentFactory,
        private readonly TriggerRegistry $triggerRegistry,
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
            $user = (string) Author::getLabel($item['started_by'] ?? null);
            $trigger = $this->triggerRegistry->getByEvent((string) ($item['trigger_ref'] ?? ''));
            $dataSource['data']['items'][$key][$this->getData('name')] = (string) match (true) {
                !empty($item['retry_of']) => __('%1, again after run %2', $user, $item['retry_of']),
                $user !== '' => $user,
                $item['trigger_type'] === WorkflowInterface::TRIGGER_TYPE_SCHEDULE => __('Schedule'),
                default => __($trigger['label'] ?? 'Event'),
            };
        }
        return $dataSource;
    }
}

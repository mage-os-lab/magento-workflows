<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Ui\Component\Listing\Column;

use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use Magento\Ui\Component\Listing\Columns\Column;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Model\PlainLanguageRenderer;
use MageOS\Workflows\Model\Suppression\PauseSwitch;
use MageOS\Workflows\Model\Trigger\TriggerRegistry;

/**
 * What starts a workflow: "Order Created" instead of "sales.order.created", or "Every weekday at
 * 07:30" with the next time below. An event no installed package declares is shown as it is.
 */
class TriggerRef extends Column
{
    /**
     * @param array<string, mixed> $components
     * @param array<string, mixed> $data
     */
    public function __construct(
        ContextInterface $context,
        UiComponentFactory $uiComponentFactory,
        private readonly TriggerRegistry $triggerRegistry,
        private readonly PlainLanguageRenderer $renderer,
        private readonly PauseSwitch $pauseSwitch,
        private readonly TimezoneInterface $timezone,
        array $components = [],
        array $data = []
    ) {
        parent::__construct($context, $uiComponentFactory, $components, $data);
    }

    /**
     * @param array<string, mixed> $dataSource
     * @return array<string, mixed>
     */
    public function prepareDataSource(array $dataSource): array
    {
        if (!isset($dataSource['data']['items'])) {
            return $dataSource;
        }

        $name = $this->getData('name');
        foreach ($dataSource['data']['items'] as &$item) {
            $triggerRef = (string) ($item['trigger_ref'] ?? '');
            if (($item['trigger_type'] ?? null) === WorkflowInterface::TRIGGER_TYPE_SCHEDULE) {
                $item['next_start'] = $this->describeNextStart($item, $triggerRef);
            }
            $item[$name] = match ($item['trigger_type'] ?? null) {
                WorkflowInterface::TRIGGER_TYPE_SCHEDULE
                    => $this->renderer->describeStart($item['trigger_type'], $triggerRef, ''),
                WorkflowInterface::TRIGGER_TYPE_MANUAL => (string) __('Started by hand'),
                default => $this->label($triggerRef),
            };
        }

        return $dataSource;
    }

    /**
     * "Next: Dec 25, 2026, 07:30", with the time as in the sentence above it
     *
     * @param array<string, mixed> $item
     */
    private function describeNextStart(array $item, string $triggerRef): string
    {
        $isOn = in_array(
            (int) ($item['status'] ?? 0),
            [WorkflowInterface::STATUS_ENABLED, WorkflowInterface::STATUS_SHADOW],
            true
        );
        if (!$isOn || $this->pauseSwitch->isPaused()) {
            return '';
        }
        $next = $this->renderer->getNextStart(
            WorkflowInterface::TRIGGER_TYPE_SCHEDULE,
            $triggerRef,
            array_values(array_filter(array_map('intval', explode(',', (string) ($item['website_ids'] ?? '')))))
        );
        return $next === null ? (string) __('Doesn\'t start any more') : (string) __(
            'Next: %1',
            $this->timezone->formatDateTime(
                $next,
                \IntlDateFormatter::MEDIUM,
                \IntlDateFormatter::SHORT,
                null,
                $next->getTimezone()->getName()
            )
        );
    }

    private function label(string $triggerRef): string
    {
        if ($triggerRef === '') {
            return '';
        }

        $trigger = $this->triggerRegistry->getByEvent($triggerRef);
        $label = !empty($trigger['label']) ? (string) __($trigger['label']) : '';

        return $label !== '' ? $label : $triggerRef;
    }
}

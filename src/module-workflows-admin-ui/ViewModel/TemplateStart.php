<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);


namespace MageOS\WorkflowsAdminUi\ViewModel;

use Magento\Framework\View\Element\Block\ArgumentInterface;
use MageOS\Workflows\Model\Template\TemplateSummary;
use MageOS\Workflows\Model\Trigger\TriggerRegistry;

/** A template can wait for other events later. Show only the one that starts it. */
class TemplateStart implements ArgumentInterface
{
    public function __construct(private readonly TriggerRegistry $triggers)
    {
    }

    /**
     * @param TemplateSummary $template
     * @return string
     */
    public function getLabel(TemplateSummary $template): string
    {
        return match ($template->getTriggerType()) {
            'manual' => (string) __('Started by hand'),
            'schedule' => (string) __('On a schedule'),
            'event' => $this->eventLabel($template->getTriggerEvent()),
            default => '',
        };
    }

    /**
     * @param string $event
     * @return string
     */
    private function eventLabel(string $event): string
    {
        $label = $this->triggers->getByEvent($event)['label'] ?? '';
        return is_string($label) && $label !== '' ? (string) __($label) : (string) __('Shop event');
    }
}

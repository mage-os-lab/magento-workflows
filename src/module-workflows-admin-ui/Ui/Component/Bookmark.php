<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Ui\Component;

/**
 * Remembers columns and saved views, but not the last filters: a list shows what its address says,
 * or else everything. A forgotten filter would hide failed runs without a word.
 */
class Bookmark extends \Magento\Ui\Component\Bookmark
{
    private const NOTHING_APPLIED = ['placeholder' => true];

    /**
     * @inheritDoc
     */
    public function prepare()
    {
        parent::prepare();
        $config = (array) $this->getData('config');
        $config['activeIndex'] = 'default';
        $config['current']['filters']['applied'] = $this->getFilters() + self::NOTHING_APPLIED;
        $config['current']['search']['value'] = $this->clean($this->getContext()->getRequestParam('search')) ?? '';
        $config['current']['paging']['current'] = 1;
        if (isset($config['views']['default']['data'])) {
            // The browser fills the default view with whatever was applied at the first visit
            $config['views']['default']['data']['filters']['applied'] = $this->getStandardFilters()
                + self::NOTHING_APPLIED;
            $config['views']['default']['data']['search']['value'] = '';
        }
        $this->setData('config', $config);
        $this->getContext()->addComponentDefinition($this->getComponentName(), $config);
    }

    /**
     * @return array<string, string|string[]>
     */
    private function getFilters(): array
    {
        $requested = $this->getContext()->getRequestParam('filters');
        if ($requested === null) {
            return $this->getStandardFilters();
        }
        $filters = [];
        foreach (is_array($requested) ? $requested : [] as $name => $value) {
            $value = is_array($value) ? array_filter(array_map($this->clean(...), $value)) : $this->clean($value);
            if (preg_match('/^\w+$/', (string) $name) && !in_array($value, [null, '', []], true)) {
                $filters[$name] = $value;
            }
        }
        return $filters;
    }

    /**
     * What is applied when the address says nothing. It shows up as a filter that can be removed.
     *
     * @return array<string, string|string[]>
     */
    private function getStandardFilters(): array
    {
        return (array) $this->getData('config/standardFilters');
    }

    /**
     * The browser runs "${...}" in the settings of a list
     */
    private function clean(mixed $value): ?string
    {
        return is_scalar($value) && !str_contains((string) $value, '${') ? trim((string) $value) : null;
    }
}

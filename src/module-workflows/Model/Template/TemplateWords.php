<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Template;

use MageOS\Workflows\Model\Editor\SearchWords;

/**
 * Everyday words that find a template: those of its start and its steps, so
 * "basket" finds the abandoned carts and "discount" every coupon.
 */
class TemplateWords
{
    private const SCHEDULER = 'MageOS_WorkflowsScheduler';

    /** @var array<string, array<string, string>>|null */
    private ?array $words = null;

    public function __construct(
        private readonly SearchWords $searchWords
    ) {
    }

    public function get(TemplateSummary $summary): string
    {
        $this->words ??= $this->searchWords->getConfig()['searchWords'];
        $requires = $summary->getRequires();
        $isScheduled = in_array(self::SCHEDULER, (array) ($requires['modules'] ?? []), true);
        $found = $isScheduled
            ? [(string) __('schedule, once a day, daily, every week, regularly, summary, digest, collect')]
            : [];
        foreach (['triggers', 'actions'] as $kind) {
            foreach ((array) ($requires[$kind] ?? []) as $code) {
                // Almost every template tells somebody something, and many look something up first
                if (preg_match('/^(notify|data|flow)\./', (string) $code) === 0) {
                    $found[] = $this->words[$kind][$code] ?? '';
                }
            }
        }
        return implode(', ', array_unique(array_filter($found)));
    }
}

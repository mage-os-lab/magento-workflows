<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Block\Adminhtml\Template;

use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use Magento\Framework\Locale\ResolverInterface;
use MageOS\Workflows\Model\Template\CompatibilityChecker;
use MageOS\Workflows\Model\Template\CompatibilityResult;
use MageOS\Workflows\Model\Template\LocalizedText;
use MageOS\Workflows\Model\Template\TemplateNeeds;
use MageOS\Workflows\Model\Template\TemplateSourceInterface;
use MageOS\Workflows\Model\Template\TemplateSummary;
use MageOS\Workflows\Model\Template\TemplateWords;
use MageOS\WorkflowsAdminUi\Model\EditorUrl;

/**
 * The gallery: one card per template, sorted by topic. What this shop can't
 * use comes last and says why.
 */
class Index extends Template
{
    /** What matters most to a shop comes first. Topics of other packages follow. */
    private const TOPICS = [
        'Sell more',
        'Get paid',
        'Stop risky orders',
        'Ship on time',
        'Look after customers',
        'Handle reviews',
        'Manage stock',
        'Keep products in order',
        'See your numbers',
        'Keep the shop tidy',
    ];

    /** @var array<string, CompatibilityResult> memoized per code */
    private array $compat = [];

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly TemplateSourceInterface $templateSource,
        private readonly CompatibilityChecker $compatibilityChecker,
        private readonly ResolverInterface $localeResolver,
        private readonly EditorUrl $editorUrl,
        private readonly TemplateWords $templateWords,
        private readonly TemplateNeeds $templateNeeds,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * Templates by topic. Within a topic, those that don't work in this shop come last.
     *
     * @return array<string, TemplateSummary[]>
     */
    public function getTopics(): array
    {
        $topics = array_fill_keys(self::TOPICS, []);
        foreach ($this->templateSource->list() as $summary) {
            $category = trim($summary->getCategory());
            $topics[$category !== '' ? $category : (string) __('Other')][] = $summary;
        }
        $topics = array_filter($topics);
        foreach ($topics as &$summaries) {
            usort(
                $summaries,
                fn (TemplateSummary $a, TemplateSummary $b): int =>
                    [!$this->isCompatible($a), $this->getTitle($a)] <=> [!$this->isCompatible($b), $this->getTitle($b)]
            );
        }
        return $topics;
    }

    public function isCompatible(TemplateSummary $summary): bool
    {
        return $this->compatibility($summary)->isCompatible();
    }

    /**
     * What has to be set up in this shop before it can be turned on
     *
     * @return array<int, array{text: string, path: string}>
     */
    public function getNeeds(TemplateSummary $summary): array
    {
        return $this->isCompatible($summary) ? $this->templateNeeds->get($summary) : [];
    }

    /**
     * @param TemplateSummary[] $templates
     * @return array<string, array<int, array{text: string, path: string}>>
     */
    public function getGalleryNeeds(array $templates): array
    {
        return $this->templateNeeds->getForTemplates(array_filter($templates, [$this, 'isCompatible']));
    }

    /**
     * @return string[]
     */
    public function getReasons(TemplateSummary $summary): array
    {
        return $this->compatibility($summary)->getMessages();
    }

    public function getTitle(TemplateSummary $summary): string
    {
        return $summary->getTitle($this->getLocale());
    }

    public function getDescription(TemplateSummary $summary): string
    {
        return $summary->getDescription($this->getLocale());
    }

    /**
     * Other words people search with
     */
    public function getWords(TemplateSummary $summary): string
    {
        return $this->templateWords->get($summary);
    }

    /**
     * The visual editor shows the template with its questions. Without it there is a page of its own.
     */
    public function getUseUrl(TemplateSummary $summary): string
    {
        return $this->editorUrl->getTemplate($summary->getCode(), $this->isCompatible($summary));
    }

    public function getCreateUrl(): string
    {
        return $this->editorUrl->get();
    }

    public function getLocale(): string
    {
        $locale = (string) $this->localeResolver->getLocale();
        return $locale !== '' ? $locale : LocalizedText::DEFAULT_LOCALE;
    }

    private function compatibility(TemplateSummary $summary): CompatibilityResult
    {
        return $this->compat[$summary->getCode()]
            ??= $this->compatibilityChecker->check($summary, $this->getLocale());
    }
}

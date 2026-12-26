<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCanvas\Model;

use Magento\Backend\Model\Auth\Session;
use Magento\Backend\Model\UrlInterface;
use Magento\Framework\Locale\ResolverInterface;
use MageOS\Workflows\Model\Option\EntityOptionSourceRegistry;
use MageOS\Workflows\Model\Template\CompatibilityChecker;
use MageOS\Workflows\Model\Template\LocalizedText;
use MageOS\Workflows\Model\Template\TemplateNeeds;
use MageOS\Workflows\Model\Template\TemplateSourceInterface;
use MageOS\Workflows\Model\Template\TemplateSummary;
use MageOS\Workflows\Model\Template\TemplateTexts;
use MageOS\Workflows\Model\Template\TemplateWords;
use MageOS\WorkflowsAdminUi\Model\Option\CreateForms;

/**
 * A template as the editor shows it: the workflow, and its open questions as form fields.
 */
class TemplateSetup
{
    private const ENTITY = 'entity:';

    public function __construct(
        private readonly TemplateSourceInterface $templateSource,
        private readonly CompatibilityChecker $compatibilityChecker,
        private readonly EntityOptionSourceRegistry $entitySources,
        private readonly ResolverInterface $localeResolver,
        private readonly Session $authSession,
        private readonly CreateForms $createForms,
        private readonly TemplateWords $templateWords,
        private readonly TemplateNeeds $templateNeeds,
        private readonly UrlInterface $url,
        private readonly TemplateTexts $texts
    ) {
    }

    /**
     * @return array<string, mixed>|null null when there is no such template, or it doesn't work in this shop
     */
    public function get(string $code): ?array
    {
        if ($code === '' || !$this->templateSource->has($code)) {
            return null;
        }
        $envelope = json_decode($this->templateSource->get($code), true);
        $locale = (string) $this->localeResolver->getLocale() ?: LocalizedText::DEFAULT_LOCALE;
        $summary = TemplateSummary::fromTemplateNode((array) ($envelope['template'] ?? []));
        if (!is_array($envelope['workflow'] ?? null)
            || !$this->compatibilityChecker->check($summary, $locale)->isCompatible()
        ) {
            return null;
        }

        return [
            'code' => $summary->getCode(),
            'version' => $summary->getVersion(),
            'title' => $summary->getTitle($locale),
            'description' => $summary->getDescription($locale),
            'questions' => $this->suggestOwnAddress(array_map(
                fn (array $parameter): array => $this->createForms->addTo($this->toField($parameter, $locale)),
                $summary->getParameters()
            )),
            'needs' => $this->getNeeds($summary),
            'workflow' => $this->texts->translate($envelope['workflow']),
        ];
    }

    /**
     * Only for the first one: a second question asks for somebody else
     *
     * @param array<int, array<string, mixed>> $questions
     * @return array<int, array<string, mixed>>
     */
    private function suggestOwnAddress(array $questions): array
    {
        $first = array_search('email', array_column($questions, 'type'), true);
        if ($first !== false && $questions[$first]['default'] === '') {
            $questions[$first]['default'] = (string) $this->authSession->getUser()?->getEmail();
        }
        return $questions;
    }

    /**
     * What isn't set up in this shop yet, with a link to the page for it, or who can do it
     *
     * @return array<int, array{text: string, url: string}>
     */
    private function getNeeds(TemplateSummary $summary): array
    {
        return array_map(
            fn (array $need): array => [
                'text' => $need['text'],
                'url' => $need['path'] === '' ? '' : $this->url->getUrl($need['path']),
            ],
            $this->templateNeeds->get($summary)
        );
    }

    /**
     * All templates that work in this shop, for the search on the first page of a new workflow
     *
     * @return array<int, array{
     *     code: string,
     *     title: string,
     *     description: string,
     *     words: string,
     *     needs: array<int, array{text: string, url: string}>,
     *     triggers: string[]
     * }>
     */
    public function getList(): array
    {
        $locale = (string) $this->localeResolver->getLocale() ?: LocalizedText::DEFAULT_LOCALE;
        $templates = [];
        foreach ($this->templateSource->list() as $summary) {
            if ($this->compatibilityChecker->check($summary, $locale)->isCompatible()) {
                $templates[] = [
                    'code' => $summary->getCode(),
                    'title' => $summary->getTitle($locale),
                    'description' => $summary->getDescription($locale),
                    'words' => $this->templateWords->get($summary),
                    'needs' => $this->getNeeds($summary),
                    'triggers' => array_values(array_map('strval', (array) ($summary->getRequires()['triggers'] ?? []))),
                ];
            }
        }
        return $templates;
    }

    /**
     * @param array<string, mixed> $parameter
     * @return array<string, mixed>
     */
    private function toField(array $parameter, string $locale): array
    {
        $type = (string) ($parameter['type'] ?? 'string');
        $field = [
            'name' => (string) ($parameter['key'] ?? ''),
            'label' => LocalizedText::resolve($parameter['label'] ?? '', $locale),
            'type' => in_array($type, ['number', 'duration', 'secret', 'email', 'url'], true) ? $type : 'text',
            'required' => !empty($parameter['required']) || $type === 'duration',
            'default' => (string) ($parameter['default'] ?? ''),
            'help' => LocalizedText::resolve($parameter['note'] ?? '', $locale),
        ] + array_intersect_key($parameter, ['min' => true, 'max' => true, 'step' => true, 'kind' => true]);
        if ($type === 'secret') {
            // The template says {{ secrets.<name> }} itself
            $field['stores'] = 'name';
        }

        $alias = str_starts_with($type, self::ENTITY) ? substr($type, strlen(self::ENTITY)) : '';
        if (!empty($parameter['options'])) {
            $field['type'] = 'select';
            $field['options'] = $parameter['options'];
        } elseif ($alias !== '' && $this->entitySources->has($alias)) {
            $field['type'] = 'select';
            $field['options_search'] = [
                'source' => $this->entitySources->sourceCode($alias),
                'min_chars' => $this->entitySources->minChars($alias),
            ];
        }
        return $field;
    }
}

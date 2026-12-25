<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Email;

use Magento\Framework\App\Area;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\MailException;
use Magento\Framework\Mail\Template\FactoryInterface;
use MageOS\Workflows\Model\Option\EmailTemplateOptionSource;

/**
 * Creates an email the way Magento's TransportBuilder does, for looking at it
 */
class TemplateRenderer
{
    public function __construct(
        private readonly FactoryInterface $templateFactory,
        private readonly EmailTemplateOptionSource $templates
    ) {
    }

    /**
     * What the merchant calls it, or its code for a template of an extension
     */
    public function getName(string $templateId): string
    {
        return (string) (array_column($this->templates->all(), 'label', 'value')[$templateId] ?? $templateId);
    }

    /**
     * @param array<string, mixed> $vars
     * @return array{subject: string, html: string}
     * @throws LocalizedException when there is no such template
     */
    public function render(string $templateId, array $vars, int $storeId): array
    {
        try {
            $template = $this->templateFactory->get($templateId);
            $template->setVars($vars)->setOptions(['area' => Area::AREA_FRONTEND, 'store' => $storeId]);
            $content = (string) $template->processTemplate();
        } catch (\UnexpectedValueException|MailException $e) {
            throw new LocalizedException(__('This email template doesn\'t exist any more. Choose another one.'), $e);
        }
        return [
            'subject' => html_entity_decode((string) $template->getSubject(), ENT_QUOTES),
            'html' => $template->isPlain() ? nl2br(htmlspecialchars($content, ENT_QUOTES)) : $content,
        ];
    }
}

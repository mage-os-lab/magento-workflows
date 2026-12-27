<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Template;

/**
 * Where the gallery gets its templates from. BundledTemplateSource reads them from
 * modules.
 *
 * @api
 */
interface TemplateSourceInterface
{
    /**
     * Lightweight summaries for the card grid (code, title, category, requires,
     * version), never the full workflow body.
     *
     * @return TemplateSummary[]
     */
    public function list(): array;

    /**
     * The raw template JSON for a code, validated downstream by TemplateInstaller.
     *
     * @throws \MageOS\Workflows\Model\Template\TemplateNotFoundException
     */
    public function get(string $code): string;

    public function has(string $code): bool;
}

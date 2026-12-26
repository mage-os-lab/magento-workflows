<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Template;

use Magento\Framework\AuthorizationInterface;
use MageOS\Workflows\Api\NeedsSetupInterface;
use MageOS\Workflows\Model\Action\ActionPool;

/**
 * What somebody has to set up before a template can run, to say it before they pick it
 */
class TemplateNeeds
{
    public function __construct(
        private readonly ActionPool $actionPool,
        private readonly AuthorizationInterface $authorization
    ) {
    }

    /**
     * @return array<int, array{text: string, path: string}> what is missing and the page of the admin for it, empty
     *     for people who can't open it
     */
    public function get(TemplateSummary $summary): array
    {
        return $this->getForTemplates([$summary])[$summary->getCode()];
    }

    /**
     * Check a connection once per action in a gallery. Keep no connection or role state between renders.
     *
     * @param TemplateSummary[] $templates
     * @return array<string, array<int, array{text: string, path: string}>>
     */
    public function getForTemplates(array $templates): array
    {
        $checked = [];
        $byTemplate = [];
        foreach ($templates as $summary) {
            $needs = [];
            foreach ((array) ($summary->getRequires()['actions'] ?? []) as $code) {
                if (!is_string($code)) {
                    continue;
                }
                if (!array_key_exists($code, $checked)) {
                    $checked[$code] = $this->forAction($code);
                }
                $missing = $checked[$code];
                if ($missing !== null) {
                    $needs[$missing['text']] = $missing;
                }
            }
            $byTemplate[$summary->getCode()] = array_values($needs);
        }
        return $byTemplate;
    }

    /**
     * The same guidance for an offered step in the editor and in a template.
     *
     * @param string $code
     * @return array{text: string, path: string}|null
     */
    public function forAction(string $code): ?array
    {
        $action = $this->actionPool->has($code) ? $this->actionPool->get($code) : null;
        $missing = $action instanceof NeedsSetupInterface ? $action->getMissingSetup() : null;
        if ($missing === null) {
            return null;
        }
        return $this->authorization->isAllowed($missing['resource'])
            ? ['text' => $missing['text'], 'path' => $missing['path']]
            : ['text' => $missing['text'] . ' ' . __('Ask your administrator to set it up.'), 'path' => ''];
    }
}

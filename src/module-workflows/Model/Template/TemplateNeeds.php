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
        $needs = [];
        foreach ((array) ($summary->getRequires()['actions'] ?? []) as $code) {
            $action = $this->actionPool->has((string) $code) ? $this->actionPool->get((string) $code) : null;
            $missing = $action instanceof NeedsSetupInterface ? $action->getMissingSetup() : null;
            if ($missing !== null) {
                $needs[$missing['text']] = $this->authorization->isAllowed($missing['resource'])
                    ? ['text' => $missing['text'], 'path' => $missing['path']]
                    : ['text' => $missing['text'] . ' ' . __('Ask your administrator to set it up.'), 'path' => ''];
            }
        }
        return array_values($needs);
    }
}

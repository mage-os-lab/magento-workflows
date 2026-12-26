<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Model\Option;

use Magento\Framework\AuthorizationInterface;
use Magento\Framework\UrlInterface;
use MageOS\Workflows\Api\CreatesOptionInterface;
use MageOS\Workflows\Model\Option\OptionSourcePool;

/**
 * Search fields whose records can be created on the spot
 */
class CreateForms
{
    public function __construct(
        private readonly OptionSourcePool $sources,
        private readonly AuthorizationInterface $authorization,
        private readonly UrlInterface $url
    ) {
    }

    /**
     * The source, if this person may create something for it
     */
    public function getSource(string $code): ?CreatesOptionInterface
    {
        $source = $this->sources->has($code) ? $this->sources->get($code) : null;

        return $source instanceof CreatesOptionInterface
            && $this->authorization->isAllowed($source->getCreateResource()) ? $source : null;
    }

    /**
     * @param array<string, mixed> $field of a form
     * @return array<string, mixed> with "create": {label, endpoint, fields} if that is possible
     */
    public function addTo(array $field): array
    {
        $code = (string) ($field['options_search']['source'] ?? '');
        $source = $code === '' ? null : $this->getSource($code);

        return $source === null ? $field : $field + ['create' => [
            'label' => $source->getCreateLabel(),
            'endpoint' => $this->url->getUrl('mageos_workflows/data/createOption', ['source' => $code]),
            'fields' => $source->getCreateForm(),
        ]];
    }
}

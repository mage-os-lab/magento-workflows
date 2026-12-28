<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Model\Source;

use Magento\Framework\Data\OptionSourceInterface;
use MageOS\Workflows\Model\ResourceModel\WorkflowTags;

class Tag implements OptionSourceInterface
{
    public function __construct(
        private readonly WorkflowTags $tags
    ) {
    }

    /**
     * @inheritDoc
     *
     * @return array<int, array<string, mixed>>
     */
    public function toOptionArray(): array
    {
        return array_map(
            static fn (string $tag): array => ['value' => $tag, 'label' => $tag, '__disableTmpl' => true],
            $this->tags->getAll()
        );
    }
}

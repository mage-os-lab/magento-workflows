<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Ui\Component\Listing\Column;

use Magento\Ui\Component\Listing\Columns\Date;
use MageOS\Workflows\Model\Lifecycle\Author;

/**
 * When a workflow was last changed, and by whom
 */
class ChangedAt extends Date
{
    /**
     * @inheritDoc
     *
     * @param array<string, mixed> $dataSource
     * @return array<string, mixed>
     */
    public function prepareDataSource(array $dataSource): array
    {
        $dataSource = parent::prepareDataSource($dataSource);
        foreach ($dataSource['data']['items'] ?? [] as $key => $item) {
            $author = Author::getLabel($item['changed_by'] ?? null);
            $dataSource['data']['items'][$key]['changed_by_note'] = $author === null ? '' : (string) __('by %1', $author);
        }
        return $dataSource;
    }
}

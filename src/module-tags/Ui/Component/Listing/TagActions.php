<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Ui\Component\Listing;

use Magento\Ui\Component\Listing\Columns\Column;

/**
 * "Rename" and "Delete" for a tag. Dialogs ask before anything happens.
 */
class TagActions extends Column
{
    /**
     * @param array<string, mixed> $dataSource
     * @return array<string, mixed>
     */
    public function prepareDataSource(array $dataSource): array
    {
        $listing = $this->getContext()->getNamespace();
        $dialog = "$listing.$listing.dialog";
        foreach (array_keys($dataSource['data']['items'] ?? []) as $index) {
            $dataSource['data']['items'][$index][$this->getData('name')] = [
                'rename' => [
                    'label' => __('Rename'),
                    'callback' => ['provider' => $dialog, 'target' => 'rename'],
                ],
                'delete' => [
                    'label' => __('Delete'),
                    'callback' => ['provider' => $dialog, 'target' => 'deleteOne'],
                ],
            ];
        }
        return $dataSource;
    }
}

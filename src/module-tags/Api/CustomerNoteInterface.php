<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Api;

/**
 * The team's note about a customer ("Internal Note" on the customer page in
 * the admin). The customer never sees it.
 *
 * @api
 */
interface CustomerNoteInterface
{
    /**
     * Get the note, an empty text when there is none
     *
     * @param int $customerId
     * @return string
     * @throws \Magento\Framework\Exception\NoSuchEntityException
     */
    public function get(int $customerId): string;

    /**
     * Replace the note. An empty text removes it.
     *
     * @param int $customerId
     * @param string $note
     * @return string the note as stored
     * @throws \Magento\Framework\Exception\LocalizedException
     */
    public function save(int $customerId, string $note): string;
}

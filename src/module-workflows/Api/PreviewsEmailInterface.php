<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Api;

use Magento\Framework\Exception\LocalizedException;

/**
 * Optional companion to ActionInterface for an action that sends an email.
 * The editor shows the email before anybody gets it, and can send a copy to
 * the signed-in admin.
 *
 * @api
 */
interface PreviewsEmailInterface
{
    /**
     * Create the email with everything around it, but don't send it.
     *
     * @param array<string, mixed> $config as execute() gets it
     * @return array{to: string, subject: string, html: string}
     * @throws LocalizedException saying what is missing
     */
    public function previewEmail(ExecutionContextInterface $ctx, array $config): array;
}

<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Lifecycle;

use Magento\Framework\Exception\LocalizedException;
use MageOS\Workflows\Api\Data\ValidationMessageInterface;
use MageOS\Workflows\Model\Validation\ValidationMessage;

/**
 * The workflow can't go live yet. The messages say what is missing.
 */
class IncompleteWorkflowException extends LocalizedException
{
    /**
     * @param ValidationMessageInterface[] $messages
     */
    public function __construct(
        private readonly array $messages
    ) {
        $errors = array_filter(
            $messages,
            static fn ($message): bool => $message->getSeverity() === ValidationMessageInterface::SEVERITY_ERROR
        );
        parent::__construct(__('%1', implode(' ', array_map([ValidationMessage::class, 'toText'], $errors))));
    }

    /**
     * @return ValidationMessageInterface[]
     */
    public function getMessages(): array
    {
        return $this->messages;
    }
}

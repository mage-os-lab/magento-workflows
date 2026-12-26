<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);


namespace MageOS\WorkflowsSales\Model\Validation;

use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Lookup\RecordAccess;
use MageOS\Workflows\Model\Validation\Check\CheckInterface;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\Workflows\Model\Validation\ValidationSubject;
use MageOS\WorkflowsSales\Observer\OrderDeletedObserver;

/** A deletion has an order ID but no live order for actions, related records or waits. */
class DeletedOrderCheck implements CheckInterface
{
    public function __construct(
        private readonly RecordAccess $access
    ) {
    }

    /**
     * @inheritDoc
     */
    public function check(ValidationSubject $subject, ValidationContext $context): array
    {
        $messages = [];
        if ($subject->getTriggerRef() === OrderDeletedObserver::EVENT_NAME) {
            if ($subject->getEntityType() !== 'deleted_order' || trim((string) $subject->getFanOut()) !== '') {
                $messages[] = ValidationMessage::error(
                    'DELETED_ORDER_TYPE',
                    (string) __('Order Deleted only provides the ID of the deleted order. Choose Deleted order.')
                );
            }
            if (!$this->access->isAllowed('deleted_order')) {
                $messages[] = ValidationMessage::error(
                    'DELETED_ORDER_ACCESS',
                    (string) __('You need permission to view orders to use Order Deleted.')
                );
            }
        }
        foreach ($subject->getDefinition()?->getSteps() ?? [] as $key => $step) {
            if (($step['type'] ?? null) === Definition::STEP_WAIT
                && ($step['config']['event'] ?? null) === OrderDeletedObserver::EVENT_NAME
            ) {
                $messages[] = ValidationMessage::error(
                    'DELETED_ORDER_WAIT',
                    (string) __('Use Order Deleted as a start. There is no order left to continue working on.'),
                    (string) $key
                );
            }
        }
        return $messages;
    }
}

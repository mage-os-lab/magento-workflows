<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTriggersCore\Plugin;

use MageOS\CommonAsyncEvents\Service\PublishingService;
use MageOS\Workflows\Model\Engine\WorkflowChain;
use MageOS\Workflows\Model\Suppression\WorkflowSuppression;
use MageOS\WorkflowsTriggersCore\Service\AfterCommit;
use MageOS\WorkflowsTriggersCore\Service\EventPublisher;

/**
 * Holds events back until the change is saved, otherwise the queue consumer can
 * be faster and find the old record or none. Also hands on the workflow chain.
 */
class PublishAfterCommitPlugin
{
    public function __construct(
        private readonly AfterCommit $afterCommit,
        private readonly WorkflowChain $workflowChain,
        private readonly WorkflowSuppression $suppression
    ) {
    }

    /**
     * @SuppressWarnings("PHPMD.UnusedFormalParameter")
     *
     * @param array<int|string, mixed> $arguments
     */
    public function aroundPublish(
        PublishingService $subject,
        callable $proceed,
        string $eventName,
        array $arguments
    ): void {
        $chain = $this->workflowChain->get();
        if ($chain !== []) {
            // Arguments the event's service method doesn't know are ignored
            $arguments[EventPublisher::KEY_CHAIN] = $chain;
            $arguments[EventPublisher::KEY_ROOT] = $this->workflowChain->getRoot();
        }
        if ($this->suppression->isSuppressed()) {
            $arguments[EventPublisher::KEY_SUPPRESSED] = true;
        }
        $this->afterCommit->run(static function () use ($proceed, $eventName, $arguments): void {
            $proceed($eventName, $arguments);
        });
    }
}

<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsActionsCore\Action\Notify;

use Magento\Framework\Notification\NotifierInterface;
use Magento\Framework\Notification\NotifierList;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\BatchCapableActionInterface;
use MageOS\Workflows\Api\ConfigFieldTypesInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Model\Action\AbstractAction;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Model\Engine\LoopItems;
use MageOS\Workflows\Model\Lookup\RecordUrls;

/**
 * notify.admin — drops a notice into the admin notification inbox, with a link to
 * the record it is about.
 */
class AdminNotification extends AbstractAction implements
    SimulateableActionInterface,
    BatchCapableActionInterface,
    DescribesOutputInterface,
    ConfigFieldTypesInterface
{
    public function __construct(
        private readonly NotifierInterface $notifier,
        private readonly NotifierList $inboxes,
        private readonly RecordUrls $recordUrls
    ) {
    }

    public function getCode(): string
    {
        return 'notify.admin';
    }

    public function getLabel(): string
    {
        return (string)__('Add Admin Notification');
    }

    public function getDescription(): string
    {
        return (string)__(
            'Shows a message under the bell at the top of the admin, for all admin users. It links to the record, '
            . 'such as the order.'
        );
    }

    public function getGroup(): string
    {
        return (string)__('Notify');
    }

    public function getApplicableEntities(): array
    {
        return [];
    }

    public function getConfigForm(): array
    {
        return [
            [
                'name' => 'title',
                'label' => (string)__('Title'),
                'type' => 'text',
                'required' => true,
                'placeholder' => (string) __('This needs a look'),
            ],
            [
                'name' => 'description',
                'label' => (string)__('Text'),
                'type' => 'textarea',
                'required' => false,
                'help' => (string)__('Plain text. HTML tags are shown as text.'),
            ],
        ];
    }

    public function getConfigFieldTypes(): array
    {
        return ['title' => self::MESSAGE, 'description' => self::MESSAGE];
    }

    public function getOutputFields(): array
    {
        return ['title' => (string)__('Title')];
    }

    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        return $this->run($ctx, $config, false);
    }

    public function simulate(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        return $this->run($ctx, $config, true);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function run(ExecutionContextInterface $ctx, array $config, bool $simulate): ActionResultInterface
    {
        $title = $this->stringConfig($config, 'title');
        if ($title === null) {
            return $this->missingConfig('title');
        }
        // Without an inbox Magento drops the message silently
        if ($this->inboxes->asArray() === []) {
            return ActionResult::failure(
                (string)__('Your shop has no admin notifications. Enable the module Magento_AdminNotification.')
            );
        }
        if ($simulate) {
            return $this->simulated((string)__('Add the admin notification "%1"', $title), ['title' => $title]);
        }
        try {
            $this->notifier->addNotice(
                $title,
                (string)$this->stringConfig($config, 'description', ''),
                $this->getLink($ctx)
            );
        } catch (\Exception $e) {
            return $this->saveFailed((string)__('The notification could not be added: %1', $e->getMessage()), $e);
        }
        return ActionResult::success(['title' => $title]);
    }

    /**
     * To the item of a loop, else to the record of the workflow, else to the run
     */
    private function getLink(ExecutionContextInterface $ctx): string
    {
        $item = $ctx->resolvePath('item');
        $type = is_array($item) ? (string)($item[LoopItems::RECORD_TYPE] ?? '') : '';

        return ($type === '' ? '' : $this->recordUrls->getLink($type, (int)($item['entity_id'] ?? 0)))
            ?: $this->recordUrls->getLink((string)($ctx->getWorkflow()['entity_type'] ?? ''), $ctx->getEntityId())
            ?: (string)$ctx->resolvePath('workflow.run_url');
    }
}

<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Action\Customer;

use Magento\Customer\Api\CustomerRepositoryInterface;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\ConfigFieldTypesInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\WorkflowsCustomer\Model\CustomerNote;

/**
 * customer.set_note: changes the team's note about the customer. Adding a text
 * that is already the end of the note does nothing, so a second run is safe.
 */
class SetNote extends AbstractCustomerAction implements
    SimulateableActionInterface,
    DescribesOutputInterface,
    ConfigFieldTypesInterface
{
    private const MODE_ADD = 'add';
    private const MODE_REPLACE = 'replace';
    private const MODE_REMOVE = 'remove';
    /** Bytes that fit into the database; MySQL cuts the rest off without a word */
    private const MAX_BYTES = 65535;

    /**
     * @param CustomerRepositoryInterface $customerRepository
     * @param CustomerNote $customerNote
     */
    public function __construct(
        CustomerRepositoryInterface $customerRepository,
        private readonly CustomerNote $customerNote
    ) {
        parent::__construct($customerRepository);
    }

    /**
     * @inheritDoc
     */
    public function getCode(): string
    {
        return 'customer.set_note';
    }

    /**
     * @inheritDoc
     */
    public function getLabel(): string
    {
        return (string)__('Set Customer Note');
    }

    /**
     * @inheritDoc
     */
    public function getDescription(): string
    {
        return (string)__('Changes the internal note on the customer page. Customers don\'t see it.');
    }

    /**
     * @inheritDoc
     */
    public function getConfigForm(): array
    {
        return [
            [
                'name' => 'mode',
                'label' => (string)__('What to do'),
                'type' => 'select',
                'required' => true,
                'default' => self::MODE_ADD,
                'options' => [
                    ['value' => self::MODE_ADD, 'label' => (string)__('Add to the current note')],
                    ['value' => self::MODE_REPLACE, 'label' => (string)__('Replace the current note')],
                    ['value' => self::MODE_REMOVE, 'label' => (string)__('Remove the note')],
                ],
            ],
            [
                'name' => 'note',
                'label' => (string)__('Note'),
                'type' => 'textarea',
                'required' => true,
                'depends' => ['mode' => [self::MODE_ADD, self::MODE_REPLACE]],
            ],
        ];
    }

    public function getConfigFieldTypes(): array
    {
        return ['note' => self::MESSAGE];
    }

    /**
     * @inheritDoc
     */
    public function getOutputFields(): array
    {
        return [
            'note' => (string)__('Note after the change'),
            'previous_note' => (string)__('Note before the change'),
        ];
    }

    /**
     * @inheritDoc
     */
    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $prepared = $this->prepare($ctx, $config);
        if ($prepared instanceof ActionResult) {
            return $prepared;
        }
        [$before, $after] = $prepared;
        try {
            $this->customerNote->save($ctx->getEntityId(), $after);
        } catch (\Exception $e) {
            return ActionResult::failure((string)__('Couldn\'t save the note: %1', $e->getMessage()), true);
        }
        return ActionResult::success(['note' => $after, 'previous_note' => $before]);
    }

    /**
     * @inheritDoc
     */
    public function simulate(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $prepared = $this->prepare($ctx, $config);
        if ($prepared instanceof ActionResult) {
            return $prepared;
        }
        return $this->simulated($prepared[1] === ''
            ? (string)__('Remove the note of %1', $this->customerName($ctx))
            : (string)__('Change the note of %1 to "%2"', $this->customerName($ctx), $prepared[1]));
    }

    /**
     * The note before and after, or why it stays the same
     *
     * @param ExecutionContextInterface $ctx
     * @param array<string, mixed> $config
     * @return array{string, string}|ActionResult
     */
    private function prepare(ExecutionContextInterface $ctx, array $config): array|ActionResult
    {
        $mode = $this->stringConfig($config, 'mode', self::MODE_ADD);
        if (!in_array($mode, [self::MODE_ADD, self::MODE_REPLACE, self::MODE_REMOVE], true)) {
            return ActionResult::failure((string)__('Choose what to do with the note in this step'));
        }
        $text = $mode === self::MODE_REMOVE ? '' : $this->stringConfig($config, 'note');
        if ($text === null) {
            return ActionResult::skipped((string)__('There\'s no text to add'));
        }
        $customer = $this->loadCustomer($ctx);

        $before = $this->customerNote->get($ctx->getEntityId());
        $after = $text;
        if ($mode === self::MODE_ADD && $before !== '') {
            // Compare whole lines: "5" isn't the end of "Called at 15"
            $after = str_ends_with("\n" . $before, "\n" . $text) ? $before : $before . "\n" . $text;
        }
        if (strlen($after) > self::MAX_BYTES) {
            return ActionResult::failure((string)__(
                'The note of customer %1 is full. Shorten it on the customer page, or replace it in this step.',
                $ctx->getEntityId()
            ));
        }
        return $after === $before
            ? ActionResult::skipped((string)__('The note doesn\'t change'))
            : [$before, $after];
    }
}

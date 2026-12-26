<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsLoyalty\Action;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Framework\Exception\NoSuchEntityException;
use MageOS\Loyalty\Model\Points;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\ConfigFieldTypesInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Model\Action\AbstractAction;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Model\Action\MissingRecordException;
use MageOS\Workflows\Model\Action\OnceGuard;
use MageOS\Workflows\Model\Engine\LoopItems;

/**
 * loyalty.change_points: gives points to a customer or takes some away, like
 * staff can do in the admin. In a workflow for orders it is the customer of
 * the order.
 */
class ChangePoints extends AbstractAction implements
    SimulateableActionInterface,
    DescribesOutputInterface,
    ConfigFieldTypesInterface
{
    private const ADD = 'add';
    private const REMOVE = 'remove';
    /** The limit of the admin form */
    private const MAX_POINTS = 1000000000;

    public function __construct(
        private readonly Points $points,
        private readonly CustomerRepositoryInterface $customerRepository,
        private readonly LoopItems $loopItems,
        private readonly OnceGuard $onceGuard
    ) {
    }

    public function getCode(): string
    {
        return 'loyalty.change_points';
    }

    public function getLabel(): string
    {
        return (string) __('Change Loyalty Points');
    }

    public function getDescription(): string
    {
        return (string) __('Gives the customer loyalty points or takes some away.');
    }

    public function getGroup(): string
    {
        return (string) __('Customer');
    }

    public function getApplicableEntities(): array
    {
        return ['customer', 'sales_order'];
    }

    public function getConfigForm(): array
    {
        return [
            [
                'name' => 'mode',
                'label' => (string) __('What to do'),
                'type' => 'select',
                'required' => true,
                'default' => self::ADD,
                'options' => [
                    [
                        'value' => self::ADD,
                        'label' => (string) __('Add points'),
                        'step_title' => (string) __('Add Loyalty Points'),
                    ],
                    [
                        'value' => self::REMOVE,
                        'label' => (string) __('Remove points'),
                        'step_title' => (string) __('Remove Loyalty Points'),
                    ],
                ],
            ],
            [
                'name' => 'points',
                'label' => (string) __('Points'),
                'type' => 'integer',
                'required' => true,
                'placeholder' => '100',
                'help' => (string) __('If a customer has fewer points than you remove, nothing changes.'),
            ],
            [
                'name' => 'comment',
                'label' => (string) __('Reason'),
                'type' => 'text',
                'required' => true,
                'placeholder' => (string) __('Happy birthday!'),
                'help' => (string) __('The customer sees it in the list of their points.'),
            ],
        ];
    }

    public function getConfigFieldTypes(): array
    {
        return ['comment' => self::MESSAGE];
    }

    public function getOutputFields(): array
    {
        return [
            'points' => (string) __('Points added or removed'),
            'balance' => (string) __('New balance'),
        ];
    }

    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $prepared = $this->prepare($ctx, $config);
        if ($prepared instanceof ActionResult) {
            return $prepared;
        }
        [$customerId, $points, $comment] = $prepared;
        $entry = [
            'comment' => mb_substr($comment, 0, 255),
            // Shown as the user in the admin
            'admin_user' => mb_substr((string) __('Workflow "%1"', $ctx->getWorkflow()['name'] ?? ''), 0, 40),
        ];
        try {
            $isDone = $this->onceGuard->once(
                $ctx,
                $this->stepKey($ctx),
                fn (): bool => $points > 0
                    ? $this->points->add($customerId, $points, Points::ADJUST, $entry)
                    : $this->points->spend($customerId, -$points, Points::ADJUST, $entry)
            );
        } catch (\Exception $e) {
            return $this->saveFailed((string) __('Couldn\'t change the points: %1', $e->getMessage()), $e);
        }
        if ($isDone === null) {
            return ActionResult::skipped((string) __('This step already changed the points'));
        }
        $balance = $this->points->getBalance($customerId);

        return $isDone
            ? ActionResult::success(['points' => $points, 'balance' => $balance])
            : $this->notEnough($balance);
    }

    public function simulate(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $prepared = $this->prepare($ctx, $config);
        if ($prepared instanceof ActionResult) {
            return $prepared;
        }
        [$customerId, $points] = $prepared;
        $balance = $this->points->getBalance($customerId);
        if ($points < 0 && $balance < -$points) {
            return $this->notEnough($balance);
        }
        return $this->simulated(
            (string) match (true) {
                $points === 1 => __('Add 1 point, the customer then has %1', $balance + 1),
                $points === -1 => __('Remove 1 point, the customer then has %1', $balance - 1),
                $points > 0 => __('Add %1 points, the customer then has %2', $points, $balance + $points),
                default => __('Remove %1 points, the customer then has %2', -$points, $balance + $points),
            },
            ['points' => $points, 'balance' => $balance + $points]
        );
    }

    /**
     * @param array<string, mixed> $config
     * @return array{0: int, 1: int, 2: string}|ActionResult the customer, the points (negative to remove
     *     some) and the reason
     */
    private function prepare(ExecutionContextInterface $ctx, array $config): array|ActionResult
    {
        foreach (['mode', 'points', 'comment'] as $required) {
            if ($this->stringConfig($config, $required) === null) {
                return $this->missingConfig($required);
            }
        }
        $points = $this->stringConfig($config, 'points');
        if (!ctype_digit((string) $points) || (int) $points < 1 || (int) $points > self::MAX_POINTS) {
            return ActionResult::failure(
                (string) __('"%1" is not a whole number between 1 and %2.', $points, self::MAX_POINTS)
            );
        }
        $mode = $this->stringConfig($config, 'mode');
        if (!in_array($mode, [self::ADD, self::REMOVE], true)) {
            return ActionResult::failure((string) __('Choose whether this step adds or removes points.'));
        }
        try {
            $customerId = $this->loopItems->findRecordId('customer', $ctx)
                ?? (int) ($ctx->getTrigger()['customer_id'] ?? 0);
            if ($customerId === 0) {
                return ActionResult::skipped((string) __('Guests have no loyalty points'));
            }
            $this->customerRepository->getById($customerId);
        } catch (NoSuchEntityException) {
            throw new MissingRecordException((string) __('Customer %1 no longer exists.', $customerId));
        }
        return [
            $customerId,
            $mode === self::REMOVE ? -(int) $points : (int) $points,
            (string) $this->stringConfig($config, 'comment'),
        ];
    }

    private function notEnough(int $balance): ActionResult
    {
        return ActionResult::failure((string) ($balance === 1
            ? __('The customer has only 1 point, so nothing was removed.')
            : __('The customer has only %1 points, so nothing was removed.', $balance)));
    }
}

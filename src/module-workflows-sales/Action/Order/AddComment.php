<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Action\Order;

use Magento\Framework\Exception\LocalizedException;
use Magento\Sales\Api\OrderRepositoryInterface;
use Magento\Sales\Model\Order;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\ConfigFieldTypesInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Model\Action\OnceGuard;
use MageOS\WorkflowsSales\Model\OrderMailer;

/**
 * order.add_comment: adds a comment to the order's history, once even if the
 * step is delivered twice.
 */
class AddComment extends AbstractOrderAction implements
    SimulateableActionInterface,
    DescribesOutputInterface,
    ConfigFieldTypesInterface
{
    /**
     * @param OrderRepositoryInterface $orderRepository
     * @param OrderMailer $mailer
     * @param OnceGuard $onceGuard
     */
    public function __construct(
        OrderRepositoryInterface $orderRepository,
        private readonly OrderMailer $mailer,
        private readonly OnceGuard $onceGuard
    ) {
        parent::__construct($orderRepository);
    }

    /**
     * @inheritDoc
     */
    public function getCode(): string
    {
        return 'order.add_comment';
    }

    /**
     * @inheritDoc
     */
    public function getLabel(): string
    {
        return (string)__('Add Order Comment');
    }

    /**
     * @inheritDoc
     */
    public function getDescription(): string
    {
        return (string)__('Adds a comment to the order, for your team or for the customer.');
    }

    /**
     * @inheritDoc
     */
    public function getConfigForm(): array
    {
        return [
            [
                'name' => 'comment',
                'label' => (string)__('Comment'),
                'type' => 'textarea',
                'required' => true,
            ],
            [
                'name' => 'is_visible_on_front',
                'label' => (string)__('Show the comment to the customer'),
                'type' => 'boolean',
                'required' => false,
                'help' => (string)__('The customer sees it on the order page in their account.'),
            ],
            [
                'name' => 'notify',
                'label' => (string)__('Email the comment to the customer'),
                'type' => 'boolean',
                'required' => false,
            ],
        ];
    }

    public function getConfigFieldTypes(): array
    {
        return ['comment' => self::MESSAGE];
    }

    /**
     * @inheritDoc
     */
    public function getOutputFields(): array
    {
        return [
            'comment_id' => (string)__('Comment ID'),
            'is_visible_on_front' => (string)__('The customer can see the comment'),
        ];
    }

    /**
     * @inheritDoc
     */
    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $comment = $this->stringConfig($config, 'comment');
        if ($comment === null) {
            return $this->missingConfig('comment');
        }

        $order = $this->loadOrder($ctx);

        $notify = $this->boolConfig($config, 'notify');
        $visible = $this->boolConfig($config, 'is_visible_on_front');
        try {
            $commentId = $this->onceGuard->once(
                $ctx,
                $this->stepKey($ctx),
                function () use ($order, $comment, $visible, $notify): int {
                    $history = $order->addCommentToStatusHistory($comment, false, $visible);
                    if ($notify) {
                        $history->setIsCustomerNotified(1);
                    }
                    $this->orderRepository->save($order);
                    return (int)$history->getEntityId();
                }
            );
        } catch (\Exception $e) {
            return ActionResult::failure(
                (string)__('Couldn\'t add the comment: %1', $this->reason($e)),
                !$e instanceof LocalizedException
            );
        }
        if ($commentId === null) {
            return ActionResult::skipped((string)__('This step already added the comment'));
        }

        $output = ['comment_id' => $commentId, 'is_visible_on_front' => $visible];
        if ($notify) {
            $output['notified'] = $this->mailer->sendComment($order, $comment);
            if (!$output['notified']) {
                return ActionResult::failure(
                    (string)__('The comment was added, but the email couldn\'t be sent.'),
                    false,
                    $output
                );
            }
        }
        return ActionResult::success($output);
    }

    /**
     * @inheritDoc
     */
    public function simulate(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $comment = $this->stringConfig($config, 'comment');
        if ($comment === null) {
            return $this->missingConfig('comment');
        }
        $order = $this->loadOrder($ctx);
        $this->rememberNoChange($ctx);
        return $this->simulated($this->boolConfig($config, 'notify')
            ? (string)__('Add "%1" to order %2 and email it to the customer', $comment, $order->getIncrementId())
            : (string)__('Add "%1" to order %2', $comment, $order->getIncrementId()));
    }
}

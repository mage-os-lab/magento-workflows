<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsNewsletter\Action\Customer;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Newsletter\Model\Subscriber;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\WorkflowsCustomer\Action\Customer\AbstractCustomerAction;
use MageOS\WorkflowsNewsletter\Model\SubscriberStatus;
use MageOS\WorkflowsNewsletter\Model\Subscriptions;

/**
 * customer.newsletter: subscribes the customer to the newsletter or
 * unsubscribes them, on the website the workflow runs for.
 */
class Newsletter extends AbstractCustomerAction implements SimulateableActionInterface, DescribesOutputInterface
{
    private const SUBSCRIBE = 'subscribe';
    private const UNSUBSCRIBE = 'unsubscribe';

    /**
     * @param CustomerRepositoryInterface $customerRepository
     * @param Subscriptions $subscriptions
     */
    public function __construct(
        CustomerRepositoryInterface $customerRepository,
        private readonly Subscriptions $subscriptions
    ) {
        parent::__construct($customerRepository);
    }

    /**
     * @inheritDoc
     */
    public function getCode(): string
    {
        return 'customer.newsletter';
    }

    /**
     * @inheritDoc
     */
    public function getLabel(): string
    {
        return (string)__('Change Newsletter Subscription');
    }

    /**
     * @inheritDoc
     */
    public function getDescription(): string
    {
        return (string)__('Subscribes the customer to your newsletter or unsubscribes them.');
    }

    /**
     * @inheritDoc
     */
    public function getConfigForm(): array
    {
        return [
            [
                'name' => 'action',
                'label' => (string)__('What to do'),
                'type' => 'select',
                'required' => true,
                'options' => [
                    [
                        'value' => self::SUBSCRIBE,
                        'label' => (string)__('Subscribe'),
                        'step_title' => (string)__('Subscribe Customer to Newsletter'),
                    ],
                    [
                        'value' => self::UNSUBSCRIBE,
                        'label' => (string)__('Unsubscribe'),
                        'step_title' => (string)__('Unsubscribe Customer from Newsletter'),
                    ],
                ],
                'help' => (string)__(
                    'Only subscribe customers who agreed to it. If your shop asks for confirmation, '
                    . 'they get an email to confirm first.'
                ),
            ],
        ];
    }

    /**
     * @inheritDoc
     */
    public function getOutputFields(): array
    {
        return ['status' => (string)__('Newsletter status')];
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
        [$action, $customer, $storeId, $subscriber] = $prepared;

        try {
            if ($action === self::SUBSCRIBE) {
                $status = (int)$this->subscriptions->subscribe($customer, $storeId)->getSubscriberStatus();
            } else {
                $this->subscriptions->unsubscribe($customer, $subscriber);
                $status = Subscriber::STATUS_UNSUBSCRIBED;
            }
        } catch (\Exception $e) {
            return ActionResult::failure(
                (string)__('Couldn\'t change the newsletter subscription: %1', $e->getMessage()),
                !$e instanceof LocalizedException
            );
        }

        return ActionResult::success([
            'action' => $action,
            'subscriber_status' => $status,
            'status' => SubscriberStatus::label($status),
        ]);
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
        return $this->simulated($prepared[0] === self::SUBSCRIBE
            ? (string)__('Subscribe %1 to the newsletter', $this->customerName($ctx))
            : (string)__('Unsubscribe %1 from the newsletter', $this->customerName($ctx)));
    }

    /**
     * What to do, customer, store and current subscription, or why there is nothing to do
     *
     * @param ExecutionContextInterface $ctx
     * @param array<string, mixed> $config
     * @return array{string, CustomerInterface, int, Subscriber|null}|ActionResult
     */
    private function prepare(ExecutionContextInterface $ctx, array $config): array|ActionResult
    {
        $action = $this->stringConfig($config, 'action');
        if (!in_array($action, [self::SUBSCRIBE, self::UNSUBSCRIBE], true)) {
            return ActionResult::failure((string)__('Choose "Subscribe" or "Unsubscribe" in this step'));
        }
        $customer = $this->loadCustomer($ctx);
        $storeId = $this->subscriptions->storeId($customer, $ctx->getStoreId());
        $subscriber = $this->subscriptions->find($customer, $storeId);
        $status = (int)$subscriber?->getSubscriberStatus();

        if ($action === self::UNSUBSCRIBE && in_array($status, [0, Subscriber::STATUS_UNSUBSCRIBED], true)) {
            return ActionResult::skipped((string)__('The customer isn\'t subscribed to the newsletter'));
        }
        if ($action === self::SUBSCRIBE && $status === Subscriber::STATUS_SUBSCRIBED) {
            return ActionResult::skipped((string)__('The customer is already subscribed to the newsletter'));
        }
        if ($action === self::SUBSCRIBE && $status === Subscriber::STATUS_NOT_ACTIVE) {
            return ActionResult::skipped((string)__('The customer has been asked to confirm the subscription'));
        }
        return [$action, $customer, $storeId, $subscriber];
    }
}

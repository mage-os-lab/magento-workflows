<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsReview\Action\Review;

use Magento\Framework\Exception\LocalizedException;
use Magento\Review\Model\ResourceModel\Review as ReviewResource;
use Magento\Review\Model\Review;
use Magento\Review\Model\ReviewFactory;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Model\Action\AbstractAction;
use MageOS\Workflows\Model\Action\ActionResult;

/**
 * review.set_status: approves or rejects the review that started the workflow.
 *
 * Review workflows run on the reviewed product, so the review comes from the
 * trigger ("review_id"). A review that already has the status isn't saved
 * again, which also keeps the workflow from starting itself.
 */
class SetStatus extends AbstractAction implements SimulateableActionInterface, DescribesOutputInterface
{
    private const STATUS_IDS = [
        'approved' => Review::STATUS_APPROVED,
        'pending' => Review::STATUS_PENDING,
        'not_approved' => Review::STATUS_NOT_APPROVED,
    ];

    /**
     * @param ReviewFactory $reviewFactory
     * @param ReviewResource $reviewResource
     */
    public function __construct(
        private readonly ReviewFactory $reviewFactory,
        private readonly ReviewResource $reviewResource
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getCode(): string
    {
        return 'review.set_status';
    }

    /**
     * @inheritDoc
     */
    public function getLabel(): string
    {
        return (string)__('Change Review Status');
    }

    /**
     * @inheritDoc
     */
    public function getDescription(): string
    {
        return (string)__('Approves or rejects the review that started the workflow.');
    }

    /**
     * @inheritDoc
     */
    public function getGroup(): string
    {
        return (string)__('Catalog');
    }

    /**
     * @inheritDoc
     */
    public function getApplicableEntities(): array
    {
        return ['catalog_product'];
    }

    /**
     * @inheritDoc
     */
    public function getAclResource(): ?string
    {
        return 'MageOS_Workflows::action_catalog';
    }

    /**
     * @inheritDoc
     */
    public function getConfigForm(): array
    {
        $options = [];
        foreach ($this->names() as $status => $name) {
            $options[] = ['value' => $status, 'label' => $name];
        }
        return [
            [
                'name' => 'status',
                'label' => (string)__('New status'),
                'type' => 'select',
                'required' => true,
                'step_title' => (string)__('Change Review Status to %1'),
                'options' => $options,
                'help' => (string)__(
                    'Only approved reviews appear in your shop. Works in workflows that start with a review.'
                ),
            ],
        ];
    }

    /**
     * @inheritDoc
     */
    public function getOutputFields(): array
    {
        return ['review_id' => (string)__('Review ID'), 'status' => (string)__('New status')];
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
        [$review, $status] = $prepared;

        try {
            $review->setStatusId(self::STATUS_IDS[$status]);
            $this->reviewResource->save($review);
            // The product's stars and number of reviews
            $review->aggregate();
        } catch (\Exception $e) {
            return ActionResult::failure(
                (string)__('Couldn\'t change the review: %1', $e->getMessage()),
                !$e instanceof LocalizedException
            );
        }

        return ActionResult::success([
            'review_id' => (int)$review->getId(),
            'status' => $status,
            'status_id' => self::STATUS_IDS[$status],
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
        [$review, $status] = $prepared;
        return $this->simulated((string)__('Set review %1 to "%2"', $review->getId(), $this->names()[$status]));
    }

    /**
     * The review and its new status, or why nothing has to change
     *
     * @param ExecutionContextInterface $ctx
     * @param array<string, mixed> $config
     * @return array{Review, string}|ActionResult
     */
    private function prepare(ExecutionContextInterface $ctx, array $config): array|ActionResult
    {
        $status = strtolower($this->stringConfig($config, 'status', ''));
        if (!isset(self::STATUS_IDS[$status])) {
            return ActionResult::failure((string)__('Choose the new status of the review in this step'));
        }
        $reviewId = $ctx->getTrigger()['review_id'] ?? null;
        if (!is_numeric($reviewId) || (int)$reviewId <= 0) {
            return ActionResult::failure((string)__(
                'There\'s no review to change. This step only works in workflows that start with a review.'
            ));
        }
        $review = $this->reviewFactory->create();
        $this->reviewResource->load($review, (int)$reviewId);
        if (!$review->getId()) {
            return ActionResult::failure((string)__('Review %1 doesn\'t exist anymore', (int)$reviewId));
        }
        return (int)$review->getStatusId() === self::STATUS_IDS[$status]
            ? ActionResult::skipped((string)__(
                'Review %1 already has the status "%2"',
                (int)$reviewId,
                $this->names()[$status]
            ))
            : [$review, $status];
    }

    /**
     * Status => name
     *
     * @return array<string, string>
     */
    private function names(): array
    {
        return [
            'approved' => (string)__('Approved'),
            'pending' => (string)__('Pending'),
            'not_approved' => (string)__('Not Approved'),
        ];
    }
}

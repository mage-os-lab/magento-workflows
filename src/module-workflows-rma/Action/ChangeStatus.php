<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsRma\Action;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\RMA\Api\CommentRepositoryInterface;
use MageOS\RMA\Api\Data\CommentInterface;
use MageOS\RMA\Api\Data\CommentInterfaceFactory;
use MageOS\RMA\Api\Data\RMAInterface;
use MageOS\RMA\Api\RMARepositoryInterface;
use MageOS\RMA\Model\RMA\StatusResolver;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\ConfigFieldTypesInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Model\Action\AbstractAction;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Model\Action\MissingRecordException;
use MageOS\Workflows\Model\Engine\LoopItems;
use MageOS\WorkflowsRma\Model\ReturnOptions;
use MageOS\WorkflowsRma\Model\Search\ReturnSource;

/**
 * return.change_status: approves, declines, closes, cancels or reopens a
 * return. Works on the return that started the workflow, or on the current
 * item of a list from "Get Returns".
 */
class ChangeStatus extends AbstractAction implements
    SimulateableActionInterface,
    DescribesOutputInterface,
    ConfigFieldTypesInterface
{
    public function __construct(
        private readonly RMARepositoryInterface $returnRepository,
        private readonly StatusResolver $statusResolver,
        private readonly ReturnOptions $options,
        private readonly CommentInterfaceFactory $commentFactory,
        private readonly CommentRepositoryInterface $commentRepository,
        private readonly StoreManagerInterface $storeManager,
        private readonly ResourceConnection $resourceConnection,
        private readonly LoopItems $loopItems
    ) {
    }

    public function getCode(): string
    {
        return 'return.change_status';
    }

    public function getLabel(): string
    {
        return (string) __('Change Return Status');
    }

    public function getDescription(): string
    {
        return (string) __('Approves, declines, closes or reopens a return, or gives it another status.');
    }

    public function getGroup(): string
    {
        return (string) __('Returns');
    }

    public function getConfigForm(): array
    {
        return [
            [
                'name' => 'status',
                'label' => (string) __('New status'),
                'type' => 'select',
                'required' => true,
                'step_title' => (string) __('Change Return Status to %1'),
                'options' => $this->options->getStatuses(),
                'help' => (string) __(
                    'The customer gets the email your shop sends for this status. '
                    . 'To reopen a return, give it an earlier status.'
                ),
            ],
            [
                'name' => 'comment',
                'label' => (string) __('Comment'),
                'type' => 'textarea',
                'required' => false,
                'help' => (string) __('Added to the return, for example the reason for your decision.'),
            ],
            [
                'name' => 'comment_visible',
                'label' => (string) __('Show the comment to the customer'),
                'type' => 'boolean',
                'required' => false,
                'help' => (string) __('The customer sees it on the page of the return.'),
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
            'return_number' => (string) __('Return number'),
            'status' => (string) __('New status'),
            'previous_status' => (string) __('Previous status'),
        ];
    }

    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $prepared = $this->prepare($ctx, $config);
        if ($prepared instanceof ActionResult) {
            return $prepared;
        }
        [$return, $statusId, $output] = $prepared;
        $comment = $this->stringConfig($config, 'comment');

        $connection = $this->resourceConnection->getConnection();
        $connection->beginTransaction();
        try {
            if ($comment !== null) {
                $this->addComment($return, $comment, $this->boolConfig($config, 'comment_visible'), $ctx);
            }
            $return->setStatusId($statusId);
            $this->returnRepository->save($return);
            $connection->commit();
        } catch (\Exception $e) {
            $connection->rollBack();
            return $this->saveFailed(
                (string) __('Couldn\'t change the status of return %1: %2', $output['return_number'], $e->getMessage()),
                $e
            );
        } catch (\Error $e) {
            $connection->rollBack();
            throw $e;
        }
        return ActionResult::success($output);
    }

    public function simulate(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        if ($this->isExample($ctx)) {
            $status = $this->stringConfig($config, 'status', '');
            $label = array_column($this->options->getStatuses(), 'label', 'value')[$status] ?? null;
            if ($label !== null) {
                return $this->simulated((string) __('Change the status of the return to "%1"', $label), [
                    'return_number' => (string) ($ctx->getTrigger()['return']['increment_id'] ?? ''),
                    'status' => $label,
                    'previous_status' => (string) ($ctx->getTrigger()['return']['status'] ?? ''),
                ]);
            }
        }
        $prepared = $this->prepare($ctx, $config);
        if ($prepared instanceof ActionResult) {
            return $prepared;
        }
        $output = $prepared[2];
        return $this->simulated(
            (string) __(
                'Change the status of return %1 from "%2" to "%3"',
                $output['return_number'],
                $output['previous_status'],
                $output['status']
            ),
            $output
        );
    }

    /**
     * Whether a test runs with an order that has no return. The return of the
     * examples is nobody's, or worse, somebody else's.
     */
    private function isExample(ExecutionContextInterface $ctx): bool
    {
        $returnId = (int) ($ctx->getTrigger()['return']['entity_id'] ?? 0);
        if ($returnId === 0 || $ctx->resolvePath('item') !== null) {
            return false;
        }
        try {
            return (int) $this->returnRepository->get($returnId)->getOrderId() !== $ctx->getEntityId();
        } catch (NoSuchEntityException) {
            return true;
        }
    }

    /**
     * @param array<string, mixed> $config
     * @return array{0: RMAInterface, 1: int, 2: array<string, string>}|ActionResult the return, its new
     *     status and the output
     */
    private function prepare(ExecutionContextInterface $ctx, array $config): array|ActionResult
    {
        $status = $this->stringConfig($config, 'status');
        if ($status === null) {
            return $this->missingConfig('status');
        }
        $statusId = $this->statusResolver->getIdByCode($status);
        if ($statusId === null) {
            return ActionResult::failure(
                (string) __('Your shop has no return status "%1" any more. Choose another one in this step.', $status)
            );
        }
        $returnId = $this->loopItems->findRecordId(ReturnSource::RECORD_TYPE, $ctx)
            ?? (int) ($ctx->getTrigger()['return']['entity_id'] ?? 0);
        if ($returnId === 0) {
            return ActionResult::failure((string) __(
                'There is no return to change. Start the workflow with a return, '
                . 'or put this step into "Repeat for each item" for the returns of "Get Returns".'
            ));
        }
        try {
            $return = $this->returnRepository->get($returnId);
        } catch (NoSuchEntityException) {
            throw new MissingRecordException((string) __('Return %1 no longer exists.', $returnId));
        }

        $labels = array_column($this->options->getStatuses(), 'label', 'value');
        $previous = (string) $this->statusResolver->getCodeById((int) $return->getStatusId());
        $number = (string) $return->getIncrementId();
        if ($previous === $status) {
            return ActionResult::skipped(
                (string) __('Return %1 already has the status "%2"', $number, $labels[$status] ?? $status)
            );
        }
        return [$return, $statusId, [
            'return_number' => $number,
            'status' => $labels[$status] ?? $status,
            'previous_status' => $labels[$previous] ?? $previous,
        ]];
    }

    private function addComment(
        RMAInterface $return,
        string $text,
        bool $isVisible,
        ExecutionContextInterface $ctx
    ): void {
        /** @var Store $store */
        $store = $this->storeManager->getStore((int) $return->getStoreId());
        // Customers read the name of the shop, not of a workflow
        $author = $isVisible
            ? (string) $store->getFrontendName()
            : (string) __('Workflow "%1"', $ctx->getWorkflow()['name'] ?? '');
        $comment = $this->commentFactory->create();
        $comment->setRmaId((int) $return->getEntityId());
        $comment->setAuthorType(CommentInterface::AUTHOR_TYPE_ADMIN);
        $comment->setAuthorName($author);
        $comment->setComment($text);
        $comment->setIsVisibleToCustomer($isVisible);
        $this->commentRepository->save($comment);
    }
}

<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsRma\Test\Unit\Action;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DataObject;
use MageOS\RMA\Api\Data\CommentInterfaceFactory;
use MageOS\RMA\Model\Comment;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Model\Action\MissingRecordException;
use MageOS\Workflows\Model\Engine\LoopItems;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Test\Unit\Stub\StubScopeConfig;
use MageOS\Workflows\Test\Unit\Stub\StubStoreManager;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use MageOS\WorkflowsRma\Action\ChangeStatus;
use MageOS\WorkflowsRma\Model\ReturnOptions;
use MageOS\WorkflowsRma\Test\Unit\Stub\FakeCommentRepository;
use MageOS\WorkflowsRma\Test\Unit\Stub\FakeReturn;
use MageOS\WorkflowsRma\Test\Unit\Stub\FakeReturnRepository;
use MageOS\WorkflowsRma\Test\Unit\Stub\FakeStatusResolver;
use PHPUnit\Framework\TestCase;

class ChangeStatusTest extends TestCase
{
    private FakeReturn $return;
    private FakeReturnRepository $returns;
    private FakeCommentRepository $comments;
    private ChangeStatus $action;
    private \ArrayObject $transactions;

    public function setUp(): void
    {
        $this->return = new FakeReturn();
        $this->returns = new FakeReturnRepository([12 => $this->return]);
        $this->comments = new FakeCommentRepository();
        $this->transactions = new \ArrayObject();
        $resource = new class ($this->transactions) extends ResourceConnection {
            public function __construct(private readonly \ArrayObject $log)
            {
            }

            public function getConnection($resourceName = self::DEFAULT_CONNECTION)
            {
                return new class ($this->log) {
                    public function __construct(private readonly \ArrayObject $log)
                    {
                    }

                    /**
                     * @param mixed[] $arguments
                     */
                    public function __call(string $name, array $arguments): void
                    {
                        $this->log->append($name);
                    }
                };
            }
        };
        $options = new class () extends ReturnOptions {
            public function __construct()
            {
            }

            public function getStatuses(): array
            {
                return [
                    ['value' => 'new_request', 'label' => 'New Request'],
                    ['value' => 'approved', 'label' => 'Approved'],
                ];
            }
        };
        $factory = new class () extends CommentInterfaceFactory {
            public function __construct()
            {
            }

            public function create(array $data = [])
            {
                return new class () extends Comment {
                    public function __construct()
                    {
                    }
                };
            }
        };
        $stores = new class () extends StubStoreManager {
            public function getStore($storeId = null)
            {
                return new DataObject(['frontend_name' => 'My Shop']);
            }
        };
        $this->action = new ChangeStatus(
            $this->returns,
            new FakeStatusResolver(),
            $options,
            $factory,
            $this->comments,
            $stores,
            $resource,
            new LoopItems(new StubScopeConfig())
        );
    }

    private function context(array $trigger = ['return' => ['entity_id' => 12]], array $item = []): ExecutionContext
    {
        $context = new ExecutionContext(
            new WorkflowExecutionStub('u', 11, 1),
            $trigger,
            [],
            ['name' => 'Returns', 'entity_type' => 'sales_order']
        );
        if ($item !== []) {
            $context->enterItem(0, $item);
        }
        return $context;
    }

    public function testChangesTheReturnThatStartedTheWorkflow(): void
    {
        $result = $this->action->execute($this->context(), ['status' => 'approved']);

        $this->assertSame(
            ['return_number' => 'RMA-12', 'status' => 'Approved', 'previous_status' => 'New Request'],
            $result->getOutput()
        );
        $this->assertSame(2, $this->return->getStatusId());
        $this->assertSame([], $this->comments->saved);
        $this->assertSame(['beginTransaction', 'commit'], $this->transactions->getArrayCopy());
    }

    public function testCustomersReadTheNameOfTheShop(): void
    {
        $config = ['status' => 'approved', 'comment' => 'Send it back', 'comment_visible' => '1'];
        $this->action->execute($this->context(), $config);
        $this->return->setStatusId(1);
        $this->action->execute($this->context(), ['comment_visible' => ''] + $config);

        $this->assertSame('My Shop', $this->comments->saved[0]['author_name']);
        $this->assertTrue($this->comments->saved[0]['is_visible_to_customer']);
        $this->assertSame(12, $this->comments->saved[0]['rma_id']);
        $this->assertStringContainsString('Workflow', $this->comments->saved[1]['author_name']);
        $this->assertFalse($this->comments->saved[1]['is_visible_to_customer']);
    }

    public function testChangesTheReturnOfTheCurrentItem(): void
    {
        $item = ['record_type' => 'sales_return', 'entity_id' => '12', 'order_id' => '99'];

        $this->assertTrue($this->action->execute($this->context([], $item), ['status' => 'approved'])->isSuccess());
        $this->assertSame(1, $this->returns->saves);
    }

    public function testSkipsAReturnThatHasTheStatusAlready(): void
    {
        $result = $this->action->execute($this->context(), ['status' => 'new_request', 'comment' => 'Again']);

        $this->assertSame(ActionResultInterface::STATUS_SKIPPED, $result->getStatus());
        $this->assertSame([], $this->comments->saved);
    }

    public function testSaysWhatIsMissing(): void
    {
        $this->assertTrue($this->action->execute($this->context(), [])->isFailure());
        $unknown = $this->action->execute($this->context(), ['status' => 'removed_status']);
        $this->assertStringContainsString('removed_status', (string) $unknown->getError());
        $without = $this->action->execute($this->context([]), ['status' => 'approved']);
        $this->assertStringContainsString('no return to change', (string) $without->getError());

        $this->expectException(MissingRecordException::class);
        $this->action->execute($this->context(['return' => ['entity_id' => 13]]), ['status' => 'approved']);
    }

    public function testAFailedSaveLeavesNoCommentAndIsTriedAgain(): void
    {
        $this->returns->throwOnSave = new \RuntimeException('Lock wait timeout');

        $result = $this->action->execute($this->context(), ['status' => 'approved', 'comment' => 'Fine']);

        $this->assertTrue($result->isRetryable());
        $this->assertSame(['beginTransaction', 'rollBack'], $this->transactions->getArrayCopy());
    }

    public function testATestRunChangesNothing(): void
    {
        $result = $this->action->simulate($this->context(), ['status' => 'approved', 'comment' => 'Fine']);

        $this->assertStringContainsString('RMA-12', $result->getOutput()['would']);
        $this->assertSame('Approved', $result->getOutput()['status']);
        $this->assertSame(1, $this->return->getStatusId());
        $this->assertSame([], $this->comments->saved);
    }

    /**
     * The examples of the trigger name a return that is missing, or that belongs to another order
     */
    public function testATestWithoutAReturnStaysGeneral(): void
    {
        $example = ['entity_id' => 13, 'increment_id' => 'RMA-000000012', 'status' => 'New Request'];
        $this->return->setData('order_id', 99);
        foreach ([13, 12] as $returnId) {
            $trigger = ['return' => ['entity_id' => $returnId] + $example];
            $result = $this->action->simulate($this->context($trigger), ['status' => 'approved']);
            $this->assertSame('Change the status of the return to "Approved"', $result->getOutput()['would']);
        }
        $trigger = ['return' => $example];
        $this->assertTrue($this->action->simulate($this->context($trigger), ['status' => 'gone'])->isFailure());
        $this->assertTrue($this->action->simulate($this->context($trigger), [])->isFailure());
    }
}

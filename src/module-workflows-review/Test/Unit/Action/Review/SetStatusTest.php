<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsReview\Test\Unit\Action\Review;

use Magento\Review\Model\Review;
use Magento\Review\Model\ResourceModel\Review as ReviewResource;
use Magento\Review\Model\ReviewFactory;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Test\Unit\Stub\WorkflowExecutionStub;
use MageOS\WorkflowsReview\Action\Review\SetStatus;
use PHPUnit\Framework\TestCase;

/**
 * The review comes from the trigger, the workflow itself runs on the product.
 */
class SetStatusTest extends TestCase
{
    /** @var int[] status of each review whose product summary was updated */
    public static array $aggregated = [];

    public function setUp(): void
    {
        self::$aggregated = [];
    }

    /**
     * @param array<int, int> $rows reviewId => current status_id
     */
    private function resource(array $rows, ?\Throwable $throwOnSave = null): ReviewResource
    {
        return new class($rows, $throwOnSave) extends ReviewResource {
            public int $saveCalls = 0;
            public ?int $savedStatus = null;

            /** @param array<int, int> $rows */
            public function __construct(private array $rows, private readonly ?\Throwable $throwOnSave)
            {
            }

            // Params are UNTYPED: the real parent is AbstractDb, whose
            // load()/save() type the model as AbstractModel — hinting the
            // narrower Review here would narrow the param (contravariance
            // violation → fatal) under real Magento.
            public function load($object, $value, $field = null): self
            {
                if (isset($this->rows[(int) $value])) {
                    $object->setData('review_id', (int) $value);
                    $object->setData('status_id', $this->rows[(int) $value]);
                }
                return $this;
            }

            public function save($object): self
            {
                $this->saveCalls++;
                if ($this->throwOnSave !== null) {
                    throw $this->throwOnSave;
                }
                $this->savedStatus = (int) $object->getStatusId();
                return $this;
            }
        };
    }

    private function factory(): ReviewFactory
    {
        return new class extends ReviewFactory {
            // Bypass the generated factory's DI constructor (ObjectManager).
            public function __construct()
            {
            }

            public function create(array $data = []): Review
            {
                // NOT `new Review()`: the real Magento\Review\Model\Review is an
                // AbstractModel with a nine-argument DI constructor (Context,
                // Registry, resource, ... ) — constructing it bare is an
                // ArgumentCountError on a full install, and only the shim's
                // DataObject-shaped stand-in tolerates it. An own no-op
                // constructor bypasses the parent's in BOTH worlds; nothing this
                // action touches needs constructor state, since the whole
                // get/set surface it uses resolves through DataObject::__call
                // over $_data.
                return new class extends Review {
                    public function __construct()
                    {
                    }

                    /**
                     * A properly constructed Review has _idFieldName = 'review_id'
                     * (AbstractModel::_init() reads it from the resource model,
                     * which is unreachable without the DI constructor), so
                     * AbstractModel::getId() would otherwise read the 'id' key and
                     * report every loaded review as missing. Untyped to match both
                     * the real AbstractModel::getId() and the shim's.
                     *
                     * @return mixed
                     */
                    public function getId()
                    {
                        return $this->getData('review_id');
                    }

                    public function aggregate()
                    {
                        SetStatusTest::$aggregated[] = $this->getData('status_id');
                        return $this;
                    }
                };
            }
        };
    }

    private function context(array $trigger): ExecutionContext
    {
        // Entity id is a PRODUCT id (review triggers ride the product); the
        // review is taken from the trigger snapshot, not the entity.
        return new ExecutionContext(new WorkflowExecutionStub(entityId: 55), $trigger);
    }

    public function testApprovesReviewFromTriggerContext(): void
    {
        $resource = $this->resource([21 => Review::STATUS_PENDING]);
        $action = new SetStatus($this->factory(), $resource);

        $result = $action->execute($this->context(['review_id' => 21]), ['status' => 'approved']);

        $this->assertTrue($result->isSuccess());
        $this->assertSame('approved', $result->getOutput()['status']);
        $this->assertSame(21, $result->getOutput()['review_id']);
        $this->assertSame(Review::STATUS_APPROVED, $result->getOutput()['status_id']);
        $this->assertSame(1, $resource->saveCalls);
        $this->assertSame(Review::STATUS_APPROVED, $resource->savedStatus);
        $this->assertSame([Review::STATUS_APPROVED], self::$aggregated, 'stars and number of reviews');
    }

    public function testRejectMapsToNotApproved(): void
    {
        $resource = $this->resource([21 => Review::STATUS_PENDING]);
        $action = new SetStatus($this->factory(), $resource);

        $result = $action->execute($this->context(['review_id' => 21]), ['status' => 'not_approved']);

        $this->assertTrue($result->isSuccess());
        $this->assertSame(Review::STATUS_NOT_APPROVED, $resource->savedStatus);
    }

    public function testTheSameStatusIsSkipped(): void
    {
        $resource = $this->resource([21 => Review::STATUS_APPROVED]);
        $action = new SetStatus($this->factory(), $resource);

        $result = $action->execute($this->context(['review_id' => 21]), ['status' => 'approved']);

        $this->assertSame(ActionResultInterface::STATUS_SKIPPED, $result->getStatus());
        $this->assertSame(0, $resource->saveCalls, 'saving again would start the workflow again');
    }

    public function testMissingReviewIdInContextFailsClearly(): void
    {
        $resource = $this->resource([21 => Review::STATUS_PENDING]);
        $action = new SetStatus($this->factory(), $resource);

        $result = $action->execute($this->context([]), ['status' => 'approved']);

        $this->assertTrue($result->isFailure());
        $this->assertFalse($result->isRetryable());
        $this->assertStringContainsString('start with a review', (string) $result->getError());
        $this->assertSame(0, $resource->saveCalls);
    }

    public function testUnknownReviewIdIsNotFound(): void
    {
        $resource = $this->resource([]);
        $action = new SetStatus($this->factory(), $resource);

        $result = $action->execute($this->context(['review_id' => 999]), ['status' => 'approved']);

        $this->assertTrue($result->isFailure());
        $this->assertStringContainsString('999', (string) $result->getError());
        $this->assertSame(0, $resource->saveCalls);
    }

    public function testMissingStatusConfigIsTerminal(): void
    {
        $action = new SetStatus($this->factory(), $this->resource([21 => Review::STATUS_PENDING]));

        $result = $action->execute($this->context(['review_id' => 21]), []);

        $this->assertTrue($result->isFailure());
        $this->assertFalse($result->isRetryable());
        $this->assertStringContainsString('status', (string) $result->getError());
    }

    public function testInvalidStatusConfigIsTerminal(): void
    {
        $action = new SetStatus($this->factory(), $this->resource([21 => Review::STATUS_PENDING]));

        $result = $action->execute($this->context(['review_id' => 21]), ['status' => 'bogus']);

        $this->assertTrue($result->isFailure());
        $this->assertFalse($result->isRetryable());
    }

    public function testSaveFailureIsRetryable(): void
    {
        $resource = $this->resource([21 => Review::STATUS_PENDING], new \RuntimeException('MySQL server has gone away'));
        $action = new SetStatus($this->factory(), $resource);

        $result = $action->execute($this->context(['review_id' => 21]), ['status' => 'approved']);

        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->isRetryable());
        $this->assertStringContainsString('gone away', (string) $result->getError());
    }

    public function testSimulateNeverTouchesTheReview(): void
    {
        $resource = $this->resource([21 => Review::STATUS_PENDING]);
        $action = new SetStatus($this->factory(), $resource);

        $result = $action->simulate($this->context(['review_id' => 21]), ['status' => 'approved']);

        $this->assertTrue($result->isSuccess());
        $this->assertTrue($result->getOutput()['simulated']);
        $this->assertSame(0, $resource->saveCalls);
    }

    public function testSimulateWithoutReviewIdFails(): void
    {
        $action = new SetStatus($this->factory(), $this->resource([]));

        $result = $action->simulate($this->context([]), ['status' => 'approved']);

        $this->assertTrue($result->isFailure());
        $this->assertStringContainsString('start with a review', (string) $result->getError());
    }

    public function testMetadataAdvertisesCatalogEntityAndAcl(): void
    {
        $action = new SetStatus($this->factory(), $this->resource([]));

        $this->assertSame('review.set_status', $action->getCode());
        $this->assertSame(['catalog_product'], $action->getApplicableEntities());
        $this->assertSame('MageOS_Workflows::action_catalog', $action->getAclResource());
        $form = $action->getConfigForm();
        $this->assertSame('status', $form[0]['name']);
    }
}

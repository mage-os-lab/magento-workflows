<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

// phpcs:disable PSR1.Classes.ClassDeclaration.MultipleClasses, PSR1.Files.SideEffects

namespace MageOS\Workflows\Model\ResourceModel\Workflow {
    if (!class_exists(CollectionFactory::class)) {
        /** Stand-in for the generated factory */
        class CollectionFactory
        {
            public function create(array $data = [])
            {
                throw new \BadMethodCallException(__METHOD__);
            }
        }
    }
}

namespace MageOS\WorkflowsAdminExtension\Test\Unit\Model {

    use MageOS\Workflows\Api\Data\WorkflowInterface;
    use MageOS\Workflows\Model\ResourceModel\Workflow\CollectionFactory;
    use MageOS\Workflows\Test\Unit\Stub\StubTriggerRegistry;
    use MageOS\Workflows\Test\Unit\Stub\WorkflowStub;
    use MageOS\WorkflowsAdminExtension\Model\StartableWorkflows;
    use MageOS\WorkflowsAdminExtension\Test\Unit\Stub\FakeAuthorization;
    use PHPUnit\Framework\TestCase;

    class StartableWorkflowsTest extends TestCase
    {
        /** @var object{filters: array<int, array<string, mixed>>} */
        private object $collections;

        public function testReturnsNamesById(): void
        {
            $subject = $this->subject([
                new WorkflowStub(['workflow_id' => 4, 'name' => 'Say thanks', 'trigger_type' => 'manual']),
                new WorkflowStub(['workflow_id' => 2, 'name' => 'Tag', 'trigger_ref' => 'sales.order.placed']),
            ]);

            self::assertSame([4 => 'Say thanks', 2 => 'Tag'], $subject->get('sales_order'));
        }

        public function testAsksOnlyForWorkflowsOfThisKindThatAreOn(): void
        {
            $subject = $this->subject([]);
            $subject->get('customer');
            $subject->get('customer');

            self::assertSame([[
                'entity_type' => 'customer',
                'status' => ['in' => [WorkflowInterface::STATUS_ENABLED, WorkflowInterface::STATUS_SHADOW]],
                'aggregation' => ['null' => true],
            ]], $this->collections->filters);
        }

        public function testLeavesOutWorkflowsThatNeedADocument(): void
        {
            $subject = $this->subject([
                new WorkflowStub(['workflow_id' => 4, 'name' => 'Invoice mail', 'trigger_ref' => 'sales.invoice.paid']),
            ]);

            self::assertSame([], $subject->get('sales_order'));
        }

        public function testReturnsNothingWithoutPermission(): void
        {
            $subject = $this->subject([new WorkflowStub(['workflow_id' => 4, 'name' => 'Say thanks'])], false);

            self::assertSame([], $subject->get('sales_order'));
            self::assertSame([], $this->collections->filters);
        }

        /**
         * @param WorkflowInterface[] $workflows
         */
        private function subject(array $workflows, bool $allowed = true): StartableWorkflows
        {
            $this->collections = new class ($workflows) extends CollectionFactory {
                public array $filters = [];

                public function __construct(private readonly array $workflows)
                {
                }

                public function create(array $data = [])
                {
                    $this->filters[] = [];
                    return $this;
                }

                public function addFieldToFilter(string $field, mixed $condition): self
                {
                    $this->filters[array_key_last($this->filters)][$field] = $condition;
                    return $this;
                }

                public function setOrder(string $field, string $direction): self
                {
                    return $this;
                }

                public function getItems(): array
                {
                    return $this->workflows;
                }
            };

            return new StartableWorkflows(
                $this->collections,
                new StubTriggerRegistry([
                    'sales.order.placed' => [],
                    'sales.invoice.paid' => ['document' => 'invoice'],
                ]),
                new FakeAuthorization(['MageOS_Workflows::manual_run' => $allowed])
            );
        }
    }
}

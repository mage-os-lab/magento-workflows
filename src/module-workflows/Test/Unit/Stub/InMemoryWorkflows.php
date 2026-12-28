<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model {

    if (!\class_exists(WorkflowFactory::class, false)) {
        class WorkflowFactory
        {
            /** @var callable */
            private $creator;

            public function __construct(callable $creator)
            {
                $this->creator = $creator;
            }

            public function create(array $data = [])
            {
                return ($this->creator)();
            }
        }
    }
}

namespace MageOS\Workflows\Test\Unit\Stub {

    use MageOS\Workflows\Model\Execution\RunControl;
    use MageOS\Workflows\Model\Lifecycle\Author;
    use MageOS\Workflows\Model\Lifecycle\WorkflowFields;
    use MageOS\Workflows\Model\Lifecycle\WorkflowHistory;
    use MageOS\Workflows\Model\Rule\ConditionTypeResolver;
    use MageOS\Workflows\Model\ResourceModel\Workflow as WorkflowResource;
    use MageOS\Workflows\Model\ResourceModel\WorkflowDraft;
    use MageOS\Workflows\Model\ResourceModel\WorkflowRevision;
    use MageOS\Workflows\Model\Workflow;
    use MageOS\Workflows\Model\WorkflowFactory;
    use MageOS\Workflows\Model\WorkflowIndex;
    use MageOS\Workflows\Model\WorkflowRepository;

    /**
     * The real repository over arrays instead of tables.
     */
    class InMemoryWorkflows
    {
        /** @var array<int, array<string, mixed>> */
        public array $rows = [];

        /** @var array<int, array<int, array<string, mixed>>> workflow ID => version => row */
        public array $revisions = [];

        /** @var array<int, array<string, mixed>> */
        public array $drafts = [];

        /** @var array<int, array<string, mixed>> */
        public array $keptDrafts = [];

        /** @var array<int, array{type: string, at: string, author: string}> */
        public array $events = [];

        public string $author = 'anna';

        /** @var string[] calls of the database connection and the schedule index, in order */
        public array $log = [];

        public function workflow(): Workflow
        {
            return (new \ReflectionClass(Workflow::class))->newInstanceWithoutConstructor();
        }

        public function factory(): WorkflowFactory
        {
            return new WorkflowFactory(fn (): Workflow => $this->workflow());
        }

        public function author(): Author
        {
            return new class ($this) extends Author {
                public function __construct(private readonly InMemoryWorkflows $store)
                {
                }

                public function getName(): string
                {
                    return $this->store->author;
                }

                public function getOwnerData(): array
                {
                    return ['enabled_by' => $this->store->author, 'enabled_by_id' => 1];
                }
            };
        }

        public function repository(): WorkflowRepository
        {
            $repository = (new \ReflectionClass(WorkflowRepository::class))->newInstanceWithoutConstructor();
            foreach ([
                'workflowFactory' => $this->factory(),
                'workflowResource' => $this->resource(),
                'revisionResource' => $this->revisionResource(),
                'workflowIndex' => $this->index(),
                'workflowFields' => new WorkflowFields(new ConditionTypeResolver()),
                'author' => $this->author(),
                'conditionTypeResolver' => new ConditionTypeResolver(['Old\Condition' => 'New\Condition']),
                'runControl' => new class extends RunControl {
                    public function __construct()
                    {
                    }

                    public function cancelFollowingDelays(int $workflowId): void
                    {
                    }
                },
                'history' => $this->history(),
            ] as $name => $value) {
                (new \ReflectionProperty($repository, $name))->setValue($repository, $value);
            }
            return $repository;
        }

        public function history(): WorkflowHistory
        {
            return new class ($this) extends WorkflowHistory {
                public function __construct(private readonly InMemoryWorkflows $store)
                {
                }

                public function add(int $workflowId, string $type): void
                {
                    $this->store->events[] = ['type' => $type, 'at' => gmdate(DATE_ATOM), 'author' => $this->store->author];
                }

                public function get(int $workflowId): array
                {
                    return array_reverse($this->store->events);
                }
            };
        }

        public function index(): WorkflowIndex
        {
            return new class ($this) extends WorkflowIndex {
                public function __construct(private readonly InMemoryWorkflows $store)
                {
                }

                public function clean(): void
                {
                    $this->store->log[] = 'clean';
                }
            };
        }

        public function resource(): WorkflowResource
        {
            return new class ($this) extends WorkflowResource {
                public function __construct(private readonly InMemoryWorkflows $store)
                {
                }

                public function getMainTable(): string
                {
                    return 'mageos_workflow';
                }

                public function getTable($tableName): string
                {
                    return $tableName;
                }

                public function getConnection()
                {
                    return new class ($this->store) {
                        public function __construct(private readonly InMemoryWorkflows $store)
                        {
                        }

                        public function __call(string $name, array $arguments): mixed
                        {
                            $this->store->log[] = $name;
                            return $this;
                        }
                    };
                }

                public function setChangedAt(int $workflowId, string $utcDate): void
                {
                    $this->store->rows[$workflowId]['updated_at'] = $utcDate;
                }

                public function load($object, $value, $field = null)
                {
                    $object->setData($this->store->rows[(int) $value] ?? []);
                    return $this;
                }

                public function save($object)
                {
                    $id = (int) ($object->getData('workflow_id') ?: count($this->store->rows) + 1);
                    $object->setData('workflow_id', $id);
                    $this->store->rows[$id] = $object->getData()
                        + ($this->store->rows[$id] ?? ['version' => 1, 'created_at' => '2026-01-01 00:00:00']);
                    return $this;
                }
            };
        }

        public function revisionResource(): WorkflowRevision
        {
            return new class ($this) extends WorkflowRevision {
                public function __construct(private readonly InMemoryWorkflows $store)
                {
                }

                public function archive(
                    int $workflowId,
                    int $version,
                    string $definition,
                    ?string $conditionsSerialized,
                    ?array $settings = null,
                    ?string $appliedAt = null,
                    ?string $appliedBy = null
                ): void {
                    $this->store->revisions[$workflowId][$version] = [
                        'version' => $version,
                        'definition' => $definition,
                        'conditions_serialized' => $conditionsSerialized,
                        'settings' => json_encode($settings),
                        'applied_at' => $appliedAt,
                        'applied_by' => $appliedBy,
                        'created_at' => gmdate('Y-m-d H:i:s'),
                    ];
                }

                public function getRevisions(int $workflowId, ?int $version = null, ?int $limit = null): array
                {
                    $rows = $this->store->revisions[$workflowId] ?? [];
                    krsort($rows);
                    $rows = array_values($version === null ? $rows : array_intersect_key($rows, [$version => true]));
                    return array_slice($rows, 0, $limit);
                }
            };
        }

        public function draftResource(): WorkflowDraft
        {
            return new class ($this) extends WorkflowDraft {
                public function __construct(private readonly InMemoryWorkflows $store)
                {
                }

                public function get(int $workflowId): ?array
                {
                    return $this->store->drafts[$workflowId] ?? null;
                }

                public function save(
                    int $workflowId,
                    array $settings,
                    int $baseVersion,
                    string $updatedAt,
                    string $author,
                    ?string $session = null
                ): void {
                    $this->store->drafts[$workflowId] = [
                        'settings' => $settings,
                        'base_version' => $baseVersion,
                        'updated_at' => $updatedAt,
                        'updated_by' => $author,
                        'session' => $session,
                    ];
                }

                public function keep(int $workflowId, array $draft): void
                {
                    $this->store->keptDrafts[] = ['draft_id' => count($this->store->keptDrafts) + 1] + $draft
                        + ['workflow_id' => $workflowId];
                }

                public function getKept(int $workflowId, ?int $draftId = null): array
                {
                    return array_values(array_filter(
                        array_reverse($this->store->keptDrafts),
                        static fn (array $draft): bool => $draft['workflow_id'] === $workflowId
                            && in_array($draftId, [null, $draft['draft_id']], true)
                    ));
                }

                public function delete(int $workflowId): void
                {
                    unset($this->store->drafts[$workflowId]);
                }
            };
        }
    }
}

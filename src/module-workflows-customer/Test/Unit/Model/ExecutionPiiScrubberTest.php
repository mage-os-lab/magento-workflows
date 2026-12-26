<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Test\Unit\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use MageOS\WorkflowsCustomer\Model\ExecutionPiiScrubber;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * GDPR erasure scrub (docs/10-security.md "PII containment" #3): after a
 * customer deletion, none of that customer's identifiers survive in the
 * scrubbed execution contexts or step results, while the audit trail
 * (execution rows, step keys, workflow metadata, non-personal order fields)
 * and every non-matching execution stay untouched. Customer-rooted
 * executions are redacted wholesale; email-bearing executions of other
 * entity types are redacted in a targeted way (email occurrences plus
 * person-field siblings of the match).
 */
class ExecutionPiiScrubberTest extends TestCase
{
    private const CUSTOMER_ID = 42;
    private const EMAIL = 'john.doe@example.com';

    private ScrubFakeConnection $connection;

    public function setUp(): void
    {
        $this->connection = new ScrubFakeConnection();

        // Customer-rooted execution of the deleted customer. Workflow 10 runs for customers, 20 for orders.
        $this->seedExecution(1, 10, self::CUSTOMER_ID, [
            'trigger' => [
                'entity_id' => self::CUSTOMER_ID,
                'email' => self::EMAIL,
                'firstname' => 'John',
                'lastname' => 'Doe',
            ],
            'steps' => ['notify' => ['to' => self::EMAIL, 'sent' => true]],
            'workflow' => ['id' => 10, 'name' => 'Welcome Series', 'version' => 3],
        ]);
        // Order-rooted execution whose snapshot carries the customer's email
        // (note the differing letter case) and person fields.
        $this->seedExecution(2, 20, 9001, [
            'trigger' => [
                'entity_id' => 9001,
                'increment_id' => '100000001',
                'grand_total' => 99.5,
                'customer_id' => self::CUSTOMER_ID,
                'customer_email' => 'John.Doe@Example.com',
                'customer_firstname' => 'John',
                'customer_lastname' => 'Doe',
                'billing_address' => [
                    'firstname' => 'John',
                    'lastname' => 'Doe',
                    'street' => '1 Main St',
                    'city' => 'Springfield',
                    'telephone' => '555-1234',
                    'email' => self::EMAIL,
                ],
            ],
            'steps' => ['send' => ['to' => self::EMAIL, 'status' => 'ok']],
            'workflow' => ['id' => 20, 'name' => 'Order Follow-Up', 'version' => 1],
        ]);
        // Same order workflow, a DIFFERENT person: must stay untouched.
        $this->seedExecution(3, 20, 9002, [
            'trigger' => ['entity_id' => 9002, 'customer_email' => 'jane@example.com',
                'customer_firstname' => 'Jane'],
            'steps' => [],
            'workflow' => ['id' => 20],
        ]);
        // Customer workflow, a DIFFERENT customer: must stay untouched.
        $this->seedExecution(4, 10, 43, [
            'trigger' => ['entity_id' => 43, 'email' => 'jane@example.com'],
            'steps' => [],
            'workflow' => ['id' => 10],
        ]);

        $this->seedStep(101, 1, ['to' => self::EMAIL, 'sent' => true], null);
        $this->seedStep(102, 1, null, 'SMTP refused recipient john.doe@example.com');
        $this->seedStep(201, 2, ['to' => self::EMAIL, 'status' => 'ok'], null);
        $this->seedStep(301, 3, ['to' => 'jane@example.com'], null);
    }

    public function testDropsWhatStepsGotAndWhatConditionsFound(): void
    {
        foreach ([1, 2, 3] as $id) {
            $this->connection->executions[$id]['condition_checks'] = '[{"label":"First name","actual":"John"}]';
        }
        foreach ([101, 201, 301] as $id) {
            $this->connection->steps[$id]['input'] = '{"text":"Dear John"}';
        }
        $this->connection->steps[201]['result'] = '{"result":true,"checks":[{"actual":"John"}]}';

        $this->scrub(self::EMAIL);

        $this->assertSame(null, $this->connection->executions[1]['condition_checks']);
        $this->assertSame(null, $this->connection->executions[2]['condition_checks']);
        $this->assertSame(null, $this->connection->steps[101]['input']);
        $this->assertSame(null, $this->connection->steps[201]['input']);
        $this->assertSame('{"result":true}', $this->connection->steps[201]['result']);
        $this->assertSame('{"text":"Dear John"}', $this->connection->steps[301]['input']);
        $this->assertStringContainsString('John', $this->connection->executions[3]['condition_checks']);
    }

    public function testErrorsOfEarlierAttemptsLoseTheEmail(): void
    {
        $this->connection->events = [
            1 => ['event_id' => 1, 'message' => 'SMTP refused John.Doe@example.com'],
            2 => ['event_id' => 2, 'message' => 'SMTP refused jane@example.com'],
        ];

        $this->scrub(self::EMAIL);

        $this->assertSame('SMTP refused [gdpr-redacted]', $this->connection->events[1]['message']);
        $this->assertSame('SMTP refused jane@example.com', $this->connection->events[2]['message']);
    }

    public function testApprovalsForgetTheCustomer(): void
    {
        $texts = static fn (string $email): array => [
            'title' => 'Order of John?',
            'instructions' => "Write to $email",
            'decision_note' => "Called $email",
            'internal_note' => "Ask $email",
            'decision_payload' => '{"reason":"John"}',
        ];
        $this->connection->approvals = [
            1 => ['approval_id' => 1, 'entity_type' => 'customer', 'entity_id' => self::CUSTOMER_ID]
                + $texts(self::EMAIL),
            2 => ['approval_id' => 2, 'entity_type' => 'sales_order', 'entity_id' => self::CUSTOMER_ID]
                + $texts('John.Doe@example.com'),
            3 => ['approval_id' => 3, 'entity_type' => 'customer', 'entity_id' => 43] + $texts('jane@example.com'),
        ];
        $others = $this->connection->approvals[3];

        $this->scrub(self::EMAIL);

        $own = $this->connection->approvals[1];
        $this->assertSame('[gdpr-redacted]', $own['title']);
        $this->assertSame([null, null, null], [$own['instructions'], $own['decision_note'], $own['decision_payload']]);
        $this->assertSame('Order of John?', $this->connection->approvals[2]['title']);
        $this->assertSame('Write to [gdpr-redacted]', $this->connection->approvals[2]['instructions']);
        $this->assertSame('Called [gdpr-redacted]', $this->connection->approvals[2]['decision_note']);
        $this->assertNull($own['internal_note']);
        $this->assertSame('Ask [gdpr-redacted]', $this->connection->approvals[2]['internal_note']);
        $this->assertSame($others, $this->connection->approvals[3]);
    }

    public function testNeedsNoPackageForApprovals(): void
    {
        $this->connection->approvals = null;

        $this->scrub(self::EMAIL);

        $this->assertSame(['gdpr_redacted' => true], $this->context(1)['trigger']);
    }

    /**
     * The customer is deleted, then the cron job runs
     */
    private function scrub(string $email): void
    {
        $scrubber = $this->scrubber();
        $scrubber->scrubForCustomer(self::CUSTOMER_ID, $email);
        $scrubber->scrubEmails();
    }

    public function testDeletingACustomerOnlyReadsTheirOwnRuns(): void
    {
        $before = $this->connection->executions[2]['context'];

        $this->scrubber()->scrubForCustomer(self::CUSTOMER_ID, self::EMAIL);

        $this->assertSame(['gdpr_redacted' => true], $this->context(1)['trigger']);
        $this->assertSame($before, $this->connection->executions[2]['context']);
        $this->assertSame([self::EMAIL], array_keys($this->connection->erasures));
        foreach ($this->connection->selects as $select) {
            $this->assertFalse($select->isWithoutKey(), 'A big shop has gigabytes of runs');
        }

        $this->scrubber()->scrubEmails();

        $this->assertStringNotContainsString('Springfield', $this->connection->executions[2]['context']);
        $this->assertSame([], $this->connection->erasures);

        $this->connection->selects = [];
        $this->scrubber()->scrubEmails();
        $this->assertCount(1, $this->connection->selects, 'Nobody was deleted, so there is nothing to read');
    }

    public function testOnePassForgetsAllDeletedCustomers(): void
    {
        $this->scrubber()->scrubForCustomer(self::CUSTOMER_ID, self::EMAIL);
        $this->scrubber()->scrubForCustomer(43, 'jane@example.com');
        $this->scrubber()->scrubEmails();

        $runs = json_encode([$this->connection->executions, $this->connection->steps]);
        $this->assertStringNotContainsString('John', $runs);
        $this->assertStringNotContainsString('Jane', $runs);
        $this->assertFalse(stripos($runs, '@example.com'));
    }

    public function testRunsOfSomebodyWhoCameBackStay(): void
    {
        $this->connection->executions[2]['triggered_at'] = gmdate('Y-m-d H:i:s', time() + 3600);
        $before = [$this->connection->executions[2], $this->connection->steps[201]];

        $this->scrub(self::EMAIL);

        $this->assertSame($before, [$this->connection->executions[2], $this->connection->steps[201]]);
    }

    public function testFindsTheEmailInLongTexts(): void
    {
        $this->seedStep(400, 3, null, str_repeat('x', 500000) . '?to=' . self::EMAIL . '&x=1');
        $this->seedStep(401, 3, null, '@@' . self::EMAIL);

        $this->scrub(self::EMAIL);

        $this->assertStringNotContainsString(self::EMAIL, $this->connection->steps[400]['error']);
        $this->assertStringNotContainsString(self::EMAIL, $this->connection->steps[401]['error']);
    }

    private function scrubber(): ExecutionPiiScrubber
    {
        return new ExecutionPiiScrubber(
            new ScrubFakeResourceConnection($this->connection),
            new NullLogger()
        );
    }

    private function seedExecution(int $id, int $workflowId, int $entityId, array $context): void
    {
        $this->connection->executions[$id] = [
            'execution_id' => $id,
            'workflow_id' => $workflowId,
            'entity_type' => $workflowId === 10 ? 'customer' : 'sales_order',
            'entity_id' => $entityId,
            'context' => json_encode($context),
            'triggered_at' => '2026-01-01 08:00:00',
        ];
    }

    private function seedStep(int $id, int $executionId, ?array $result, ?string $error): void
    {
        $this->connection->steps[$id] = [
            'step_execution_id' => $id,
            'execution_id' => $executionId,
            'result' => $result === null ? null : json_encode($result),
            'error' => $error,
        ];
    }

    private function context(int $executionId): array
    {
        return json_decode((string) $this->connection->executions[$executionId]['context'], true);
    }

    public function testCustomerRootedExecutionIsRedactedWholesaleKeepingTheAuditTrail(): void
    {
        $this->scrub(self::EMAIL);

        $raw = (string) $this->connection->executions[1]['context'];
        $this->assertStringNotContainsString(self::EMAIL, $raw);
        $this->assertStringNotContainsString('John', $raw);
        $this->assertStringNotContainsString('Doe', $raw);

        $context = $this->context(1);
        $this->assertSame(['gdpr_redacted' => true], $context['trigger']);
        // Step KEYS survive (which steps ran is audit data), outputs do not.
        $this->assertSame(['notify' => ['gdpr_redacted' => true]], $context['steps']);
        // Workflow metadata carries no PII and survives verbatim.
        $this->assertSame(['id' => 10, 'name' => 'Welcome Series', 'version' => 3], $context['workflow']);
    }

    public function testCustomerRootedStepResultsAndErrorsAreScrubbed(): void
    {
        $this->scrub(self::EMAIL);

        $this->assertSame(
            ['gdpr_redacted' => true],
            json_decode((string) $this->connection->steps[101]['result'], true)
        );
        $error = (string) $this->connection->steps[102]['error'];
        $this->assertStringNotContainsString(self::EMAIL, $error);
        $this->assertStringContainsString('SMTP refused recipient', $error);
        $this->assertStringContainsString(ExecutionPiiScrubber::REDACTED, $error);
    }

    public function testEmailBearingOrderExecutionLosesTheCustomersIdentifiersButKeepsOrderData(): void
    {
        $this->scrub(self::EMAIL);

        // The deleted customer's email must not survive anywhere, in any case.
        $this->assertFalse(stripos((string) $this->connection->executions[2]['context'], self::EMAIL));

        $trigger = $this->context(2)['trigger'];
        $redacted = ExecutionPiiScrubber::REDACTED;
        $this->assertSame($redacted, $trigger['customer_email']);
        // Person-field siblings of the email match are redacted too.
        $this->assertSame($redacted, $trigger['customer_firstname']);
        $this->assertSame($redacted, $trigger['customer_lastname']);
        $this->assertSame($redacted, $trigger['billing_address']['firstname']);
        $this->assertSame($redacted, $trigger['billing_address']['street']);
        $this->assertSame($redacted, $trigger['billing_address']['telephone']);
        // Non-personal order data is the audit trail and survives.
        $this->assertSame('100000001', $trigger['increment_id']);
        $this->assertSame(99.5, $trigger['grand_total']);
        $this->assertSame(9001, $trigger['entity_id']);
    }

    public function testEmailBearingStepResultsAreScrubbedTargetedly(): void
    {
        $this->scrub(self::EMAIL);

        $result = json_decode((string) $this->connection->steps[201]['result'], true);
        $this->assertStringNotContainsString(self::EMAIL, (string) $this->connection->steps[201]['result']);
        // Targeted scrub: non-personal output keys survive.
        $this->assertSame('ok', $result['status']);
    }

    /**
     * Results of steps inside a loop are only in their rows, not in the context
     */
    public function testStepsOfALoopAreScrubbedInRunsThatDontNameTheCustomer(): void
    {
        for ($i = 0; $i < 600; $i++) {
            $this->seedStep(1000 + $i, 3, ['output' => ['items' => [
                ['email' => self::EMAIL, 'firstname' => 'John', 'group_id' => '1'],
                ['email' => 'jane@example.com', 'firstname' => 'Jane'],
            ]]], null);
        }
        $this->seedStep(2000, 3, null, 'No mail to ' . self::EMAIL);

        $this->scrub(self::EMAIL);

        $redacted = ExecutionPiiScrubber::REDACTED;
        foreach ([1000, 1599] as $id) {
            $this->assertSame(
                [
                    ['email' => $redacted, 'firstname' => $redacted, 'group_id' => '1'],
                    ['email' => 'jane@example.com', 'firstname' => 'Jane'],
                ],
                json_decode((string) $this->connection->steps[$id]['result'], true)['output']['items']
            );
        }
        $this->assertSame('No mail to ' . $redacted, $this->connection->steps[2000]['error']);
    }

    public function testNonMatchingExecutionsAndStepsAreUntouched(): void
    {
        $before3 = $this->connection->executions[3]['context'];
        $before4 = $this->connection->executions[4]['context'];
        $beforeStep = $this->connection->steps[301]['result'];

        $this->scrub(self::EMAIL);

        $this->assertSame($before3, $this->connection->executions[3]['context']);
        $this->assertSame($before4, $this->connection->executions[4]['context']);
        $this->assertSame($beforeStep, $this->connection->steps[301]['result']);
    }

    public function testScrubIsIdempotent(): void
    {
        $this->scrub(self::EMAIL);
        $afterFirst = [
            array_map(static fn (array $r) => $r['context'], $this->connection->executions),
            $this->connection->steps,
        ];

        $this->scrub(self::EMAIL);

        $this->assertSame($afterFirst, [
            array_map(static fn (array $r) => $r['context'], $this->connection->executions),
            $this->connection->steps,
        ]);
    }

    public function testEmptyEmailStillScrubsCustomerRootedExecutions(): void
    {
        // deleteById on an already-vanished registry entry can leave the hook
        // without an email; the id-rooted pass must still run, and the
        // email pass must not turn into a match-everything LIKE.
        $before2 = $this->connection->executions[2]['context'];

        $this->scrub('');

        $this->assertSame(['gdpr_redacted' => true], $this->context(1)['trigger']);
        $this->assertSame($before2, $this->connection->executions[2]['context']);
    }

    public function testCorruptContextOnACustomerRootedRowIsOverwrittenEntirely(): void
    {
        $this->connection->executions[5] = [
            'execution_id' => 5,
            'workflow_id' => 10,
            'entity_type' => 'customer',
            'entity_id' => self::CUSTOMER_ID,
            'triggered_at' => '2026-01-01 08:00:00',
            'context' => '{not json' . self::EMAIL,
        ];

        $this->scrub(self::EMAIL);

        // Unknowable content must be assumed to carry PII.
        $this->assertSame(['gdpr_redacted' => true], $this->context(5)['trigger']);
        $this->assertStringNotContainsString(self::EMAIL, (string) $this->connection->executions[5]['context']);
    }
}

/**
 * Chainable select recorder for the scrub queries.
 */
class ScrubFakeSelect extends Select
{
    public string $table = '';

    /** @var string[] */
    public array $columns = [];

    /** @var array<int, array{0: string, 1: mixed}> */
    public array $wheres = [];

    public ?int $limit = null;

    public function __construct()
    {
    }

    public function __clone()
    {
    }

    public function from($table, $columns = '*', $schema = null): self
    {
        $this->table = (string) (is_array($table) ? reset($table) : $table);
        $this->columns = is_array($columns) ? array_values($columns) : [(string) $columns];
        return $this;
    }

    public function join($table, $condition, $columns = '*', $schema = null): self
    {
        array_push($this->columns, ...$columns);
        return $this;
    }

    /**
     * Reads every row of a table that can be huge
     */
    public function isWithoutKey(): bool
    {
        return array_diff(array_column($this->wheres, 0), ['execution_id > ?', 'step_execution_id > ?']) === [];
    }

    public function where($condition, $value = null, $type = null): self
    {
        $this->wheres[] = [(string) $condition, $value];
        return $this;
    }

    public function order($spec): self
    {
        return $this;
    }

    public function limit($count = null, $offset = null): self
    {
        $this->limit = (int) $count;
        return $this;
    }
}

/**
 * In-memory execution, step and history tables evaluating the scrubber's WHERE
 * shapes ("entity_type = ?", "entity_id = ?",
 * "execution_id > ?", "execution_id IN (?)") plus the
 * per-row updates it issues.
 */
class ScrubFakeConnection
{
    /** @var array<int, array<string, mixed>> */
    private array $sentEmails = [];

    private const APPROVAL_TABLE = 'mageos_workflow_approval';
    private const EVENT_TABLE = 'mageos_workflow_execution_event';
    private const EXECUTION_TABLE = 'mageos_workflow_execution';
    private const STEP_TABLE = 'mageos_workflow_execution_step';

    /** @var array<int, array<string, mixed>> */
    public array $events = [];

    /** @var array<int, array<string, mixed>> */
    public array $executions = [];

    /** @var array<int, array<string, mixed>> */
    public array $steps = [];

    /** @var array<int, array<string, mixed>>|null null without the package */
    public ?array $approvals = [];

    public function isTableExists($tableName, $schemaName = null): bool
    {
        return $tableName === self::APPROVAL_TABLE && $this->approvals !== null;
    }

    public function tableColumnExists($tableName, $columnName, $schemaName = null): bool
    {
        return $tableName === self::APPROVAL_TABLE && $columnName === 'internal_note';
    }

    /** @var array<string, string> email => time */
    public array $erasures = [];

    /** @var ScrubFakeSelect[] */
    public array $selects = [];

    public function select(): ScrubFakeSelect
    {
        return new ScrubFakeSelect();
    }

    public function insertOnDuplicate(string $table, array $row): int
    {
        $this->erasures[$row['email']] = $row['erased_at'];
        return 1;
    }

    public function fetchPairs(ScrubFakeSelect $select): array
    {
        $this->selects[] = $select;
        return $this->erasures;
    }

    public function delete(string $table, array $where): int
    {
        // The list of sent emails is covered by the integration test
        unset($this->erasures[$where['email = ?'] ?? '']);
        return 1;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function fetchAll($select, $bind = [], $fetchMode = null): array
    {
        $this->selects[] = $select;
        $matched = $this->matchedRows($select);
        return array_map(
            function (array $row) use ($select): array {
                $projected = [];
                $row += $this->executions[$row['execution_id'] ?? 0] ?? [];
                foreach ($select->columns as $column) {
                    $projected[$column] = $row[$column] ?? null;
                }
                return $projected;
            },
            $matched
        );
    }

    /**
     * @return array<int, mixed>
     */
    public function fetchCol($select, $bind = []): array
    {
        $column = $select->columns[0] ?? null;
        return array_map(
            static fn (array $r) => $column !== null ? ($r[$column] ?? null) : reset($r),
            $this->matchedRows($select)
        );
    }

    public function update($table, array $data, $where = ''): int
    {
        $rows = &$this->tableRows((string) $table);
        $updated = 0;
        foreach ($rows as $id => $row) {
            if ($this->matchesWheres($row, $this->normalizedWheres(is_array($where) ? $where : []))) {
                $rows[$id] = array_merge($row, $data);
                $updated++;
            }
        }
        return $updated;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function matchedRows(ScrubFakeSelect $select): array
    {
        $rows = $this->tableRows($select->table);
        $matched = array_values(array_filter(
            $rows,
            fn (array $row) => $this->matchesWheres($row, $select->wheres)
        ));
        usort($matched, static fn (array $a, array $b) => (reset($a) <=> reset($b)));
        if ($select->limit !== null) {
            $matched = array_slice($matched, 0, $select->limit);
        }
        return $matched;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function &tableRows(string $table): array
    {
        switch ($table) {
            case self::APPROVAL_TABLE:
                return $this->approvals;
            case self::EVENT_TABLE:
                return $this->events;
            case self::EXECUTION_TABLE:
                return $this->executions;
            case self::STEP_TABLE:
                return $this->steps;
            case 'mageos_workflow_email':
                return $this->sentEmails;
        }
        throw new \RuntimeException('Unknown table ' . $table);
    }

    /**
     * @param array<string, mixed> $where update()-style map
     * @return array<int, array{0: string, 1: mixed}>
     */
    private function normalizedWheres(array $where): array
    {
        $normalized = [];
        foreach ($where as $condition => $value) {
            $normalized[] = [(string) $condition, $value];
        }
        return $normalized;
    }

    /**
     * @param array<int, array{0: string, 1: mixed}> $wheres
     */
    private function matchesWheres(array $row, array $wheres): bool
    {
        foreach ($wheres as [$condition, $value]) {
            if (!$this->matchesCondition($row, $condition, $value)) {
                return false;
            }
        }
        return true;
    }

    private function matchesCondition(array $row, string $condition, mixed $value): bool
    {
        if (str_ends_with($condition, ' IS NOT NULL')) {
            return isset($row[strtok($condition, ' ')]);
        }
        $parts = preg_split('/\s+/', trim($condition));
        $column = $parts[0] ?? '';
        $operator = strtoupper($parts[1] ?? '=');
        $actual = $row[$column] ?? null;
        return match ($operator) {
            '=' => (string) $actual === (string) $value,
            '>' => $actual !== null && (int) $actual > (int) $value,
            'IN' => in_array(
                (string) $actual,
                array_map('strval', is_array($value) ? $value : [$value]),
                true
            ),
            default => false,
        };
    }
}

class ScrubFakeResourceConnection extends ResourceConnection
{
    public function __construct(private readonly ScrubFakeConnection $connection)
    {
    }

    public function getConnection($resourceName = self::DEFAULT_CONNECTION)
    {
        return $this->connection;
    }

    public function getTableName($modelEntity, $connectionName = self::DEFAULT_CONNECTION)
    {
        return (string) $modelEntity;
    }
}

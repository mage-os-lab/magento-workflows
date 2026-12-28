<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Model\Rule\HydrationProviderInterface;
use Psr\Log\LoggerInterface;

/**
 * Removes a deleted customer from stored runs (docs/10-security.md, "PII
 * containment"). The runs themselves stay.
 *
 *  1. Runs about the customer: all data of the trigger and the steps goes.
 *  2. Runs about anything else whose data contains the email address: the
 *     address goes, and what is next to it, such as name and street
 *     (PII_SIBLING_KEYS). Results of steps are searched on their own, those
 *     inside a loop aren't in the data of the run. Only the text tells whether
 *     a run contains the address, so a cron job reads all of them once a night.
 *
 * In both, the inputs of steps and the values conditions have found go, too:
 * they can name the person in any text.
 *
 * Approvals about the customer lose all their texts, others the email address.
 *
 * The list of sent emails forgets those to the customer, and the subjects of all others that
 * came from these runs.
 *
 * Not found: data of the customer without the email address anywhere in the same
 * run, and what is collected for a digest. It goes when old runs are deleted.
 */
class ExecutionPiiScrubber
{
    public const REDACTED = '[gdpr-redacted]';
    public const REDACTION_MARKER_KEY = 'gdpr_redacted';

    private const EXECUTION_TABLE = 'mageos_workflow_execution';
    private const STEP_TABLE = 'mageos_workflow_execution_step';
    private const EVENT_TABLE = 'mageos_workflow_execution_event';
    private const EMAIL_TABLE = 'mageos_workflow_email';
    /** Of the package for approvals, which a shop may not have */
    private const APPROVAL_TABLE = 'mageos_workflow_approval';
    /** Emails of deleted customers that scrubEmails() has to look for */
    private const ERASURE_TABLE = 'mageos_workflow_erasure';

    /** A run can have more than a megabyte */
    private const BATCH_SIZE = 100;

    /**
     * Keys redacted alongside an email match in the same associative array.
     * Covers Magento's flat order/quote snapshot fields (customer_*), the
     * customer DTO's own field names, and address-record fields.
     */
    private const PII_SIBLING_KEYS = [
        'email', 'customer_email',
        'firstname', 'customer_firstname',
        'lastname', 'customer_lastname',
        'middlename', 'customer_middlename',
        'prefix', 'customer_prefix',
        'suffix', 'customer_suffix',
        'dob', 'customer_dob',
        'taxvat', 'customer_taxvat',
        'gender', 'customer_gender',
        'customer_note',
        'telephone', 'fax', 'company', 'vat_id',
        'street', 'city', 'postcode', 'region',
        // Orders found by a "Get data" step
        'billing_city', 'billing_postcode', 'billing_region',
        'shipping_city', 'shipping_postcode', 'shipping_region',
        'remote_ip', 'x_forwarded_for',
    ];

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Scrub the customer's own executions now, and leave the rest to scrubEmails().
     * Idempotent — a second run over already-scrubbed rows changes nothing.
     */
    public function scrubForCustomer(int $customerId, string $email): void
    {
        $scrubbed = $this->scrubCustomerRootedExecutions($customerId, $email);
        $this->scrubApprovalsOf($customerId);
        if ($email !== '') {
            $this->deleteSentEmails([$email]);
            $this->resourceConnection->getConnection()->insertOnDuplicate(
                $this->resourceConnection->getTableName(self::ERASURE_TABLE),
                ['email' => $email, 'erased_at' => gmdate('Y-m-d H:i:s')]
            );
        }

        if ($scrubbed > 0) {
            $this->logger->info(sprintf(
                'GDPR erasure: scrubbed %d workflow execution(s) of deleted customer %d',
                $scrubbed,
                $customerId
            ));
        }
    }

    /**
     * Cron job: forget the emails of all customers deleted since the last time
     */
    public function scrubEmails(): void
    {
        $connection = $this->resourceConnection->getConnection();
        $erasureTable = $this->resourceConnection->getTableName(self::ERASURE_TABLE);
        $emails = $connection->fetchPairs($connection->select()->from($erasureTable, ['email', 'erased_at']));
        if ($emails === []) {
            return;
        }

        $scrubbed = $this->scrubEmailBearingExecutions($emails);
        $this->scrubEmailBearingSteps($emails);
        $texts = array_map('strval', array_keys($emails));
        $this->deleteSentEmails($texts);
        $this->scrubHistory($texts);
        $this->scrubApprovals($texts);
        foreach ($emails as $email => $erasedAt) {
            $connection->delete($erasureTable, ['email = ?' => (string) $email, 'erased_at = ?' => $erasedAt]);
        }
        $this->logger->info(sprintf(
            'GDPR erasure: scrubbed %d workflow execution(s) with the emails of %d deleted customer(s)',
            $scrubbed,
            count($emails)
        ));
    }

    /**
     * Forget the customer in the run that is executing right now
     *
     * It writes its data back after every step and would undo the scrubbing of
     * its own row. In a loop over customers the run isn't about this one, so
     * everything else stays: the next items and later steps need it.
     *
     * @param ExecutionContextInterface $ctx
     * @param string $email
     * @return void
     */
    public function scrubContext(ExecutionContextInterface $ctx, string $email): void
    {
        if (!$ctx instanceof ExecutionContext) {
            return;
        }
        $marker = [self::REDACTION_MARKER_KEY => true];
        $trigger = $ctx->getTrigger();
        $isAboutCustomer = $ctx->getIteration() === null
            || ($email !== '' && strcasecmp((string) ($trigger['email'] ?? ''), $email) === 0);

        if ($isAboutCustomer || $email !== '') {
            $ctx->setTrigger($isAboutCustomer ? $marker : $this->scrubArrayForEmail($trigger, $email));
        }
        foreach ($ctx->getSteps() as $stepKey => $output) {
            if ($ctx->getIteration() === null) {
                $ctx->setStepOutput((string) $stepKey, $marker);
            } elseif ($email !== '') {
                $ctx->setStepOutput((string) $stepKey, $this->scrubArrayForEmail($output, $email));
            }
        }
    }

    /**
     * Pass 1: full context/step redaction of executions rooted on the
     * deleted customer entity.
     */
    private function scrubCustomerRootedExecutions(int $customerId, string $email): int
    {
        $connection = $this->resourceConnection->getConnection();
        $executionTable = $this->resourceConnection->getTableName(self::EXECUTION_TABLE);
        $scrubbed = 0;
        $cursor = 0;
        do {
            $rows = $connection->fetchAll(
                $connection->select()
                    ->from($executionTable, ['execution_id', 'context'])
                    ->where('entity_type = ?', HydrationProviderInterface::TYPE_CUSTOMER)
                    ->where('entity_id = ?', $customerId)
                    ->where('execution_id > ?', $cursor)
                    ->order('execution_id')
                    ->limit(self::BATCH_SIZE)
            );
            if ($rows === []) {
                break;
            }

            $executionIds = [];
            foreach ($rows as $row) {
                $executionId = (int) $row['execution_id'];
                $executionIds[] = $executionId;
                $cursor = max($cursor, $executionId);

                $redacted = $this->redactContextWholesale($row['context'] ?? null);
                if ($redacted !== null) {
                    $connection->update(
                        $executionTable,
                        ['context' => $redacted, 'condition_checks' => null],
                        ['execution_id = ?' => $executionId]
                    );
                }
            }

            $this->scrubStepsOf($executionIds, $email === '' ? [] : [$email], true);
            $this->scrubSubjects($executionIds);
            $scrubbed += count($executionIds);
        } while (count($rows) === self::BATCH_SIZE);

        return $scrubbed;
    }

    /**
     * Pass 2: targeted redaction of executions (any entity type) whose
     * context carries the email of a deleted customer.
     *
     * @param array<string, string> $emails email => when the customer was deleted
     */
    private function scrubEmailBearingExecutions(array $emails): int
    {
        $connection = $this->resourceConnection->getConnection();
        $executionTable = $this->resourceConnection->getTableName(self::EXECUTION_TABLE);

        $scrubbed = 0;
        $select = $connection->select()->from($executionTable, ['execution_id', 'context', 'triggered_at']);
        foreach ($this->readAll($select, 'execution_id') as $row) {
            $found = $this->findEmails((string) $row['context'], $emails, (string) $row['triggered_at']);
            if ($found === []) {
                continue;
            }
            $data = $this->decodeJson($row['context']);
            if ($data !== null) {
                $connection->update(
                    $executionTable,
                    ['context' => $this->encodeContext($this->scrubArray($data, $found)), 'condition_checks' => null],
                    ['execution_id = ?' => (int) $row['execution_id']]
                );
                $scrubbed++;
            }
            $this->scrubStepsOf([(int) $row['execution_id']], $found, false);
            $trigger = $data['trigger'] ?? [];
            if (in_array(
                strtolower((string) ($trigger['customer_email'] ?? $trigger['email'] ?? '')),
                array_map('strtolower', $found),
                true
            )) {
                $this->scrubSubjects([(int) $row['execution_id']]);
            }
        }

        return $scrubbed;
    }

    /**
     * The items of a loop leave nothing in the context
     *
     * @param array<string, string> $emails email => when the customer was deleted
     */
    private function scrubEmailBearingSteps(array $emails): void
    {
        $select = $this->resourceConnection->getConnection()->select()
            ->from(
                ['step' => $this->resourceConnection->getTableName(self::STEP_TABLE)],
                ['step_execution_id', 'input', 'result', 'error']
            )
            ->join(
                ['run' => $this->resourceConnection->getTableName(self::EXECUTION_TABLE)],
                'run.execution_id = step.execution_id',
                ['triggered_at']
            );
        foreach ($this->readAll($select, 'step_execution_id') as $row) {
            $text = $row['input'] . ' ' . $row['result'] . ' ' . $row['error'];
            $found = $this->findEmails($text, $emails, (string) $row['triggered_at']);
            if ($found !== []) {
                $this->scrubStep($row, $found, false);
            }
        }
    }

    /**
     * Errors of earlier attempts
     *
     * @param string[] $emails
     */
    private function scrubHistory(array $emails): void
    {
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName(self::EVENT_TABLE);
        $select = $connection->select()->from($table, ['event_id', 'message'])->where('message IS NOT NULL');
        foreach ($this->readAll($select, 'event_id') as $row) {
            $message = str_ireplace($emails, self::REDACTED, (string) $row['message']);
            if ($message !== $row['message']) {
                $connection->update($table, ['message' => $message], ['event_id = ?' => (int) $row['event_id']]);
            }
        }
    }

    /**
     * @param string[] $emails
     */
    private function deleteSentEmails(array $emails): void
    {
        $this->resourceConnection->getConnection()->delete(
            $this->resourceConnection->getTableName(self::EMAIL_TABLE),
            ['recipient IN (?)' => $emails]
        );
    }

    /**
     * Emails to the team about this customer can have the name in their subject
     *
     * @param int[] $executionIds runs that are about the customer
     */
    private function scrubSubjects(array $executionIds): void
    {
        $this->resourceConnection->getConnection()->update(
            $this->resourceConnection->getTableName(self::EMAIL_TABLE),
            ['subject' => self::REDACTED],
            ['execution_id IN (?)' => $executionIds]
        );
    }

    /**
     * Questions about this customer
     */
    private function scrubApprovalsOf(int $customerId): void
    {
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName(self::APPROVAL_TABLE);
        $columns = $this->approvalTexts($table);
        if ($columns !== []) {
            $connection->update(
                $table,
                ['title' => self::REDACTED, 'decision_payload' => null] + array_fill_keys($columns, null),
                ['entity_type = ?' => HydrationProviderInterface::TYPE_CUSTOMER, 'entity_id = ?' => $customerId]
            );
        }
    }

    /**
     * Questions that mention an email
     *
     * @param string[] $emails
     */
    private function scrubApprovals(array $emails): void
    {
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName(self::APPROVAL_TABLE);
        $columns = $this->approvalTexts($table);
        if ($columns === []) {
            return;
        }
        $select = $connection->select()->from($table, ['approval_id', ...$columns]);
        foreach ($this->readAll($select, 'approval_id') as $row) {
            $texts = array_filter(array_diff_key($row, ['approval_id' => 1]), 'is_string');
            $scrubbed = str_ireplace($emails, self::REDACTED, $texts);
            if ($scrubbed !== $texts) {
                $connection->update($table, $scrubbed, ['approval_id = ?' => (int) $row['approval_id']]);
            }
        }
    }

    /**
     * The optional approval module can be installed without internal notes.
     *
     * @return string[]
     */
    private function approvalTexts(string $table): array
    {
        $connection = $this->resourceConnection->getConnection();
        if (!$connection->isTableExists($table)) {
            return [];
        }
        $columns = ['title', 'instructions', 'decision_note'];
        if ($connection->tableColumnExists($table, 'internal_note')) {
            $columns[] = 'internal_note';
        }
        return $columns;
    }

    /**
     * @return \Generator<int, array<string, mixed>> all rows, a few at a time
     */
    private function readAll(Select $select, string $idField): \Generator
    {
        $cursor = 0;
        do {
            $rows = $this->resourceConnection->getConnection()->fetchAll(
                (clone $select)->where($idField . ' > ?', $cursor)->order($idField)->limit(self::BATCH_SIZE)
            );
            yield from $rows;
            $cursor = (int) (end($rows)[$idField] ?? 0);
        } while (count($rows) === self::BATCH_SIZE);
    }

    /**
     * @param array<string, string> $emails email => when the customer was deleted
     * @param string $startedAt a run that started later is about somebody who came back
     * @return string[] those that the text contains
     */
    private function findEmails(string $text, array $emails, string $startedAt): array
    {
        // Everything with an @ between spaces, quotes or tags. Each part is read once, however long it is.
        preg_match_all('/(?<![^\s"<>])[^\s"<>@]*+@[^\s"<>]*+/', $text, $parts);
        $parts = implode("\n", array_unique($parts[0]));

        return $parts === '' ? [] : array_map('strval', array_keys(array_filter(
            $emails,
            static fn (string $erasedAt, int|string $email): bool =>
                $startedAt <= $erasedAt && stripos($parts, (string) $email) !== false,
            ARRAY_FILTER_USE_BOTH
        )));
    }

    /**
     * Full-redact mode replaces the result JSON wholesale, targeted mode
     * email-scrubs it; both replace email occurrences inside the error text.
     *
     * @param int[] $executionIds
     * @param string[] $emails
     */
    private function scrubStepsOf(array $executionIds, array $emails, bool $fullRedact): void
    {
        // A run with a loop can have thousands of rows
        $select = $this->resourceConnection->getConnection()->select()
            ->from(
                $this->resourceConnection->getTableName(self::STEP_TABLE),
                ['step_execution_id', 'input', 'result', 'error']
            )
            ->where('execution_id IN (?)', $executionIds);
        foreach ($this->readAll($select, 'step_execution_id') as $row) {
            $this->scrubStep($row, $emails, $fullRedact);
        }
    }

    /**
     * @param array<string, mixed> $row
     * @param string[] $emails
     */
    private function scrubStep(array $row, array $emails, bool $fullRedact): void
    {
        $update = [];
        if ($row['input'] !== null) {
            $update['input'] = null;
        }

        $result = $this->decodeJson($row['result']);
        if ($fullRedact && (string) $row['result'] !== '') {
            $update['result'] = $this->encodeContext([self::REDACTION_MARKER_KEY => true]);
        } elseif ($result !== null) {
            $redacted = $this->scrubArray(array_diff_key($result, ['checks' => 1]), $emails);
            if ($redacted !== $result) {
                $update['result'] = $this->encodeContext($redacted);
            }
        }

        $error = str_ireplace($emails, self::REDACTED, (string) $row['error']);
        if ($error !== (string) $row['error']) {
            $update['error'] = $error;
        }

        if ($update !== []) {
            $this->resourceConnection->getConnection()->update(
                $this->resourceConnection->getTableName(self::STEP_TABLE),
                $update,
                ['step_execution_id = ?' => (int) $row['step_execution_id']]
            );
        }
    }

    /**
     * Wholesale redaction for customer-rooted rows: the trigger snapshot and
     * every step output become {"gdpr_redacted": true}; step keys and the
     * workflow metadata block survive. A NULL/empty context stays untouched;
     * corrupt JSON is overwritten entirely (its content is unknowable, so it
     * must be assumed to carry PII).
     *
     * @return string|null new context JSON, or null when nothing needs writing
     */
    private function redactContextWholesale(?string $raw): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        $marker = [self::REDACTION_MARKER_KEY => true];

        $data = $this->decodeJson($raw);
        if ($data === null) {
            return $this->encodeContext(['trigger' => $marker, 'steps' => [], 'workflow' => []]);
        }

        $steps = [];
        if (is_array($data['steps'] ?? null)) {
            $steps = array_fill_keys(array_keys($data['steps']), $marker);
        }

        return $this->encodeContext([
            'trigger' => $marker,
            'steps' => $steps,
            'workflow' => is_array($data['workflow'] ?? null) ? $data['workflow'] : [],
        ]);
    }

    /**
     * @param array<int|string, mixed> $data
     * @param string[] $emails
     * @return array<int|string, mixed>
     */
    private function scrubArray(array $data, array $emails): array
    {
        foreach ($emails as $email) {
            $data = $this->scrubArrayForEmail($data, $email);
        }
        return $data;
    }

    /**
     * Depth-first email scrub: every string value containing the email has
     * it replaced; an associative array in which any immediate string member
     * matched additionally has its PII_SIBLING_KEYS members redacted (the
     * email anchors attribution of the surrounding person record).
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function scrubArrayForEmail(array $data, string $email): array
    {
        $matched = false;
        foreach ($data as $value) {
            if (is_string($value) && stripos($value, $email) !== false) {
                $matched = true;
                break;
            }
        }

        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->scrubArrayForEmail($value, $email);
            } elseif (is_string($value) && stripos($value, $email) !== false) {
                $data[$key] = str_ireplace($email, self::REDACTED, $value);
            }
            if ($matched
                && $data[$key] !== null
                && $data[$key] !== ''
                && in_array(strtolower((string) $key), self::PII_SIBLING_KEYS, true)
            ) {
                $data[$key] = self::REDACTED;
            }
        }

        return $data;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeJson(?string $raw): ?array
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        try {
            $decoded = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Encode preserving {} (not []) for empty maps, matching the engine's
     * persistContext() so the stored JSON shape stays stable.
     *
     * @param array<string, mixed> $data
     */
    private function encodeContext(array $data): string
    {
        foreach (['trigger', 'steps', 'workflow'] as $key) {
            if (array_key_exists($key, $data) && $data[$key] === []) {
                $data[$key] = new \stdClass();
            }
        }
        return (string) json_encode($data);
    }
}

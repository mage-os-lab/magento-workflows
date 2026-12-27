<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Email;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Select;
use Magento\Framework\Mail\EmailMessageInterface;
use MageOS\Workflows\Api\Data\WorkflowExecutionInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use Psr\Log\LoggerInterface;

/**
 * Who got which email from a workflow. Counts every email that leaves the shop while a step
 * runs, also Magento's own ones about orders and those of other extensions.
 *
 * The rows go together with their run, and with a customer who is deleted. As arrays they have
 * execution_id, recipient, subject, is_to_customer and sent_at (UTC).
 */
class SentEmails
{
    public const TABLE = 'mageos_workflow_email';

    /** Where the data of a record or an item has the address of the customer */
    private const CUSTOMER_FIELDS = ['customer_email', 'email'];

    private const MAX_LENGTH = 255;
    private const MAX_OF_RUN = 1000;

    private ?WorkflowExecutionInterface $execution = null;

    /** @var string[] in lower case */
    private array $customerAddresses = [];

    public function __construct(
        private readonly ResourceConnection $resourceConnection,
        private readonly LoggerInterface $logger
    ) {
    }

    /**
     * Run a step, or something else for a run, and remember the emails it sends
     *
     * @return mixed what $work returns
     */
    public function during(ExecutionContextInterface $ctx, callable $work): mixed
    {
        $addresses = [];
        foreach ([$ctx->getTrigger(), (array) $ctx->resolvePath('item')] as $data) {
            foreach (self::CUSTOMER_FIELDS as $field) {
                $addresses[] = $data[$field] ?? null;
            }
        }
        return $this->with($ctx->getExecution(), $addresses, $work);
    }

    /**
     * @param array<int, mixed> $customerAddresses
     */
    public function with(WorkflowExecutionInterface $execution, array $customerAddresses, callable $work): mixed
    {
        $before = [$this->execution, $this->customerAddresses];
        $this->execution = $execution;
        $this->customerAddresses = array_map('strtolower', array_filter($customerAddresses, 'is_string'));
        try {
            return $work();
        } finally {
            [$this->execution, $this->customerAddresses] = $before;
        }
    }

    /**
     * An email has left the shop. Not from a workflow: nothing happens.
     */
    public function add(EmailMessageInterface $message): void
    {
        $executionId = (int) $this->execution?->getExecutionId();
        if ($executionId === 0) {
            return;
        }
        try {
            $rows = [];
            foreach ([...$message->getTo(), ...($message->getCc() ?? []), ...($message->getBcc() ?? [])] as $address) {
                $recipient = trim($address->getEmail());
                $rows[strtolower($recipient)] = [
                    'execution_id' => $executionId,
                    'step_key' => (string) $this->execution?->getCurrentStep(),
                    'recipient' => mb_substr($recipient, 0, self::MAX_LENGTH),
                    'subject' => mb_substr($this->decode((string) $message->getSubject()), 0, self::MAX_LENGTH),
                    'is_to_customer' => (int) in_array(strtolower($recipient), $this->customerAddresses, true),
                    'sent_at' => gmdate('Y-m-d H:i:s'),
                ];
            }
            if ($rows !== []) {
                $this->resourceConnection->getConnection()->insertMultiple(
                    $this->resourceConnection->getTableName(self::TABLE),
                    array_values($rows)
                );
            }
        } catch (\Throwable $e) {
            // The email is out, so the step did its job
            $this->logger->error(
                sprintf('An email of run %d is missing in the list of emails: %s', $executionId, $e->getMessage()),
                ['exception' => $e]
            );
        }
    }

    /**
     * @return array<int, array<string, mixed>> newest first
     */
    public function getTo(string $address, int $limit): array
    {
        return $this->fetch($this->getSelect($limit)->where('email.recipient = ?', $address));
    }

    /**
     * What the runs for a record sent, to whomever
     *
     * @return array<int, array<string, mixed>> newest first
     */
    public function getOfRecord(string $entityType, int $entityId, int $limit): array
    {
        return $this->fetch(
            $this->getSelect($limit)
                ->join(
                    ['execution' => $this->resourceConnection->getTableName('mageos_workflow_execution')],
                    'execution.execution_id = email.execution_id',
                    []
                )
                ->where('execution.entity_type = ?', $entityType)
                ->where('execution.entity_id = ?', $entityId)
        );
    }

    /**
     * @return array<int, array<string, mixed>> with step_key, in the order they were sent
     */
    public function getOfRun(int $executionId): array
    {
        return array_reverse($this->fetch(
            $this->getSelect(self::MAX_OF_RUN)->columns('step_key')->where('email.execution_id = ?', $executionId)
        ));
    }

    /**
     * Runs that sent an email to addresses that start with this one, newest first
     *
     * @return int[]
     */
    public function findRuns(string $address, int $limit): array
    {
        if (trim($address) === '') {
            return [];
        }
        $connection = $this->resourceConnection->getConnection();

        return array_map('intval', $connection->fetchCol(
            $connection->select()
                ->distinct()
                ->from($this->resourceConnection->getTableName(self::TABLE), 'execution_id')
                ->where('recipient LIKE ?', addcslashes(trim($address), '%_\\') . '%')
                ->order('execution_id DESC')
                ->limit($limit)
        ));
    }

    private function getSelect(int $limit): Select
    {
        return $this->resourceConnection->getConnection()->select()
            ->from(
                ['email' => $this->resourceConnection->getTableName(self::TABLE)],
                ['execution_id', 'recipient', 'subject', 'is_to_customer', 'sent_at']
            )
            ->order('email.email_id DESC')
            ->limit($limit);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function fetch(Select $select): array
    {
        return array_map(static fn (array $row): array => [
            'execution_id' => (int) $row['execution_id'],
            'is_to_customer' => (bool) $row['is_to_customer'],
        ] + $row, $this->resourceConnection->getConnection()->fetchAll($select));
    }

    /**
     * Older versions of Magento hand out the subject as it is in the header
     */
    private function decode(string $subject): string
    {
        return str_contains($subject, '=?') ? (iconv_mime_decode($subject, 2, 'UTF-8') ?: $subject) : $subject;
    }
}

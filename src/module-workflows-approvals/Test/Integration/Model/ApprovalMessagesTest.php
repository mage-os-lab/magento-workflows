<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsApprovals\Test\Integration\Model;

use Magento\TestFramework\Helper\Bootstrap;
use Magento\TestFramework\Mail\Template\TransportBuilderMock;
use MageOS\Workflows\Model\Execution\RunControl;
use MageOS\Workflows\Model\Queue\ExecuteConsumer;
use MageOS\WorkflowsApprovals\Api\Data\ApprovalInterface;
use MageOS\WorkflowsApprovals\Cron\SendReminders;
use MageOS\WorkflowsApprovals\Model\Exception\ApprovalDecisionException;
use MageOS\WorkflowsApprovals\Test\Integration\_files\ApprovalTestTrait;
use PHPUnit\Framework\TestCase;

/**
 * What people hear about an approval, and that they stop hearing about it once it is over
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 */
class ApprovalMessagesTest extends TestCase
{
    use ApprovalTestTrait;

    public function testTheEmailHasWhatItTakesToDecide(): void
    {
        $uuid = $this->taskUuid($this->park());
        $message = Bootstrap::getObjectManager()->get(TransportBuilderMock::class)->getSentMessage();
        $html = quoted_printable_decode((string) $message?->getBody()->bodyToString());

        self::assertSame('Please decide: Cancel <b>this</b> order?', $message->getSubject());
        self::assertStringContainsString('Cancel &lt;b&gt;this&lt;/b&gt; order?', $html);
        self::assertMatchesRegularExpression('~didn.*t pay\.<br ?/?>\s+Call first\.~', $html);
        self::assertStringContainsString('Tell the customer', $html);
        self::assertStringContainsString('nothing else happens', $html);
        self::assertStringContainsString('approval/view/uuid/' . $uuid . '/', $html);
        self::assertStringNotContainsString('/key/', $html);
    }

    public function testTheMessageBehindTheBellHasALinkAndGoesAwayAfterTheDecision(): void
    {
        $executionId = $this->park();
        $message = $this->message($this->taskUuid($executionId));

        self::assertSame('Cancel <b>this</b> order?', $message['title']);
        self::assertStringNotContainsString('http', $message['description']);
        self::assertSame('0', (string) $message['is_read']);

        $this->approvalService()->decide(
            $this->taskUuid($executionId),
            ApprovalInterface::STATUS_REJECTED,
            null,
            [],
            'admin',
            '1'
        );
        self::assertSame('1', (string) $this->message($this->taskUuid($executionId))['is_read']);
    }

    public function testAsksAgainUntilSomebodyDecides(): void
    {
        $executionId = $this->park(['remind_every' => 'PT1H']);
        $uuid = $this->taskUuid($executionId);
        $this->db()->update($this->table('mageos_workflow_approval'), ['remind_at' => '2020-01-01 00:00:00']);
        $reminders = Bootstrap::getObjectManager()->get(SendReminders::class);
        $reminders->execute();
        $reminders->execute();

        $subject = Bootstrap::getObjectManager()->get(TransportBuilderMock::class)->getSentMessage()->getSubject();
        self::assertSame('Reminder, please decide: Cancel <b>this</b> order?', $subject);
        self::assertSame(2, (int) $this->db()->fetchOne(
            'SELECT COUNT(*) FROM ' . $this->table('adminnotification_inbox') . ' WHERE url LIKE ?',
            '%' . $uuid . '%'
        ));
        self::assertGreaterThan(gmdate('Y-m-d H:i:s'), $this->taskRow($executionId)['remind_at']);
    }

    /**
     * A username can change hands while the question waits. Neither the reminder nor the decision goes with it.
     */
    public function testAQuestionForOnePersonStaysWithTheAccount(): void
    {
        $annasId = $this->addUser('anna', 'Anna');
        $emilsId = $this->addUser('emil', 'Emil');
        $executionId = $this->park(['assignee_user' => 'anna', 'notify_emails' => null, 'remind_every' => 'PT1H']);
        self::assertSame($annasId, (int) $this->taskRow($executionId)['assignee_user_id']);
        self::assertSame('anna@example.com', $this->getLastRecipient());

        $this->db()->update($this->table('admin_user'), ['username' => 'anna.test'], ['user_id = ?' => $annasId]);
        $this->db()->update($this->table('admin_user'), ['username' => 'anna'], ['user_id = ?' => $emilsId]);
        $this->db()->update($this->table('mageos_workflow_approval'), ['remind_at' => '2020-01-01 00:00:00']);
        Bootstrap::getObjectManager()->get(SendReminders::class)->execute();
        self::assertSame('anna@example.com', $this->getLastRecipient());

        $decide = fn (int $userId): string => $this->approvalService()->decide(
            $this->taskUuid($executionId),
            ApprovalInterface::STATUS_APPROVED,
            null,
            [],
            'admin',
            (string) $userId
        )->getStatus();
        try {
            $decide($emilsId);
            self::fail('Somebody with the username of another account could decide');
        } catch (ApprovalDecisionException $exception) {
            self::assertSame('Only Anna Test can decide this.', $exception->getMessage());
        }
        self::assertSame(ApprovalInterface::STATUS_APPROVED, $decide($annasId));
    }

    public function testADecisionIsACommentOfTheOrderThatOnlyTheTeamSees(): void
    {
        $executionId = $this->park();
        $this->approvalService()->decide(
            $this->taskUuid($executionId),
            ApprovalInterface::STATUS_REJECTED,
            null,
            [],
            'admin',
            '1',
            'She called us'
        );
        $comment = $this->db()->fetchRow(
            'SELECT * FROM ' . $this->table('sales_order_status_history') . ' WHERE parent_id = 4242'
        );
        self::assertStringEndsWith('rejected: "Cancel <b>this</b> order?". Internal note: "She called us".', $comment['comment']);
        self::assertSame([0, 0], [(int) $comment['is_visible_on_front'], (int) $comment['is_customer_notified']]);
    }

    public function testCancelingTheRunClosesItsApproval(): void
    {
        $executionId = $this->park();
        Bootstrap::getObjectManager()->get(RunControl::class)->cancel($executionId);

        self::assertSame(ApprovalInterface::STATUS_ORPHANED, $this->taskStatus($executionId));
        self::assertSame('1', (string) $this->message($this->taskUuid($executionId))['is_read']);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function park(array $config = []): int
    {
        $definition = $this->approvalDefinition(array_filter($config + [
            'title' => 'Cancel <b>this</b> order?',
            'instructions' => "The customer didn't pay.\nCall first.",
            'notify_emails' => ['boss@example.com'],
        ]));
        $definition['steps']['gate']['on_approved'] = 'tell';
        $definition['steps']['tell'] = [
            'type' => 'action', 'action' => 'order.add_comment', 'config' => ['comment' => 'x'], 'next' => null,
        ];
        $definition['ui'] = ['nodes' => ['tell' => ['title' => 'Tell the customer']]];
        unset($definition['steps']['approved_end']);
        $workflow = $this->createWorkflow(['definition' => $definition]);
        $this->seedOrder(4242);
        $executionId = (int) $this->seedExecution(
            (int) $workflow->getWorkflowId(),
            $workflow->getDefinition(),
            4242,
            1
        )->getExecutionId();
        Bootstrap::getObjectManager()->get(ExecuteConsumer::class)->process((string) $executionId);

        return $executionId;
    }

    private function addUser(string $username, string $firstname): int
    {
        $this->db()->insert($this->table('admin_user'), [
            'username' => $username,
            'firstname' => $firstname,
            'lastname' => 'Test',
            'email' => $username . '@example.com',
            'password' => 'none',
            'is_active' => 1,
        ]);
        $userId = (int) $this->db()->lastInsertId($this->table('admin_user'));
        $this->seedAdminRole($firstname, $userId);

        return $userId;
    }

    private function getLastRecipient(): string
    {
        $message = Bootstrap::getObjectManager()->get(TransportBuilderMock::class)->getSentMessage();

        return (string) $message?->getTo()[0]->getEmail();
    }

    /**
     * @return array<string, mixed>
     */
    private function message(string $uuid): array
    {
        return (array) $this->db()->fetchRow(
            $this->db()->select()->from($this->table('adminnotification_inbox'))
                ->where('url LIKE ?', '%/uuid/' . $uuid . '/%')
        );
    }
}

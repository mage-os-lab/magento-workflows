<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Test\Integration\Controller\Adminhtml;

use Magento\Framework\Acl\Builder;
use Magento\TestFramework\TestCase\AbstractBackendController;
use MageOS\Workflows\Model\Execution\RunControl;
use MageOS\Workflows\Model\Execution\RunHistory;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;

/**
 * The page of a run says what happened, with the names from the editor
 *
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class RunPageTest extends AbstractBackendController
{
    use WorkflowEngineTestTrait;

    /**
     * @var string
     */
    protected $uri = 'backend/mageos_workflows/execution/view';

    /**
     * @var string
     */
    protected $resource = 'MageOS_Workflows::view';

    public function testKeepsEveryAttemptAndTheNameOfTheStep(): void
    {
        $executionId = $this->seedRun('failed', 'No connection <b>');
        $history = $this->_objectManager->get(RunHistory::class);
        $history->add([$executionId], RunHistory::FAILED, null, 'tell', 'Wrong password');
        $history->add([$executionId], RunHistory::CONTINUED, 'Dora', 'tell');
        $history->add([$executionId], RunHistory::FAILED, null, 'tell', 'No connection <b>');

        $body = $this->load($executionId);

        self::assertStringContainsString('<strong>Tell the warehouse</strong>', $body);
        self::assertStringContainsString('Tell the warehouse: No connection &lt;b&gt;', $body);
        self::assertStringContainsString('failed. Wrong password', $body);
        self::assertStringContainsString('tried again by Dora.', $body);
        // The last attempt is the state of the step already
        self::assertStringNotContainsString('failed. No connection', $body);
        self::assertStringContainsString('data-refresh="0"', $body);
        self::assertStringContainsString('Try again now', $body);
        self::assertStringNotContainsString('No connection <b>', $body);
    }

    public function testSaysToWhomAStepWrote(): void
    {
        $executionId = $this->seedRun('complete', null);
        $this->db()->insert($this->table('mageos_workflow_email'), [
            'execution_id' => $executionId,
            'step_key' => 'tell',
            'recipient' => 'boss@example.com',
            'subject' => 'Please <b>decide',
        ]);

        self::assertStringContainsString(
            '<p>Email to boss@example.com: Please &lt;b&gt;decide</p>',
            $this->load($executionId)
        );
    }

    public function testSaysWhoCanceledTheRun(): void
    {
        $executionId = $this->seedRun('waiting', null);
        $this->_objectManager->get(RunControl::class)->cancel($executionId);

        $body = $this->load($executionId);

        self::assertStringContainsString('Canceled by ', $body);
        self::assertStringNotContainsString('>Skipped<', $body);
        self::assertStringContainsString('Continue', $body);
    }

    public function testNoStepOfACanceledRunIsStillRunning(): void
    {
        $executionId = $this->seedRun('running', null);
        $this->_objectManager->get(RunControl::class)->cancel($executionId);

        self::assertStringNotContainsString('>Running<', $this->load($executionId));
    }

    public function testLooksForNewsWhileTheRunGoesOn(): void
    {
        self::assertStringContainsString('data-refresh="15"', $this->load($this->seedRun('waiting', null)));
    }

    public function testSaysWhenTheNextAttemptIsWithoutPermissionForTheRecord(): void
    {
        $executionId = $this->seedRun('waiting', 'The customer Ben is unknown');
        $this->db()->update(
            $this->table('mageos_workflow_execution'),
            ['waiting_for' => 'retry'],
            ['execution_id = ?' => $executionId]
        );
        $this->_objectManager->get(Builder::class)->getAcl()
            ->deny($this->_auth->getUser()->getRoles(), 'Magento_Sales::actions_view');

        $body = $this->load($executionId);

        self::assertStringContainsString('Next attempt: ', $body);
        self::assertStringNotContainsString('at the latest', $body);
        self::assertStringNotContainsString('customer Ben', $body);
    }

    private function load(int $executionId): string
    {
        $this->getRequest()->setParam('execution_id', $executionId);
        $this->dispatch($this->uri);

        return (string) $this->getResponse()->getBody();
    }

    private function seedRun(string $status, ?string $error): int
    {
        $workflow = $this->createWorkflow(['definition' => [
            'schema' => 1,
            'entry' => 'tell',
            'steps' => ['tell' => [
                'type' => 'action', 'action' => 'order.add_comment', 'config' => ['comment' => 'x'], 'next' => null,
            ]],
            'ui' => ['nodes' => ['tell' => ['title' => 'Tell the warehouse']]],
        ]]);
        $executionId = (int) $this->seedExecution((int) $workflow->getWorkflowId(), $workflow->getDefinition(), 1, 1)
            ->getExecutionId();
        $this->db()->update(
            $this->table('mageos_workflow_execution'),
            ['status' => $status, 'current_step' => 'tell', 'waiting_for' => $status === 'waiting' ? 'time' : null],
            ['execution_id = ?' => $executionId]
        );
        $this->db()->insert($this->table('mageos_workflow_execution_step'), [
            'execution_id' => $executionId,
            'step_key' => 'tell',
            'status' => $status,
            'error' => $error,
            'resume_at' => $status === 'waiting' ? gmdate('Y-m-d H:i:s', time() + 3600) : null,
        ]);
        return $executionId;
    }
}

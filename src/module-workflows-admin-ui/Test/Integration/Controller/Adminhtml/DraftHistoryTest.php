<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Test\Integration\Controller\Adminhtml;

use Magento\TestFramework\TestCase\AbstractBackendController;
use MageOS\Workflows\Model\Lifecycle\VersionHistory;
use MageOS\Workflows\Model\Lifecycle\WorkflowLifecycle;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;

/**
 * What the editor saved in earlier sessions can be brought back
 *
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class DraftHistoryTest extends AbstractBackendController
{
    use WorkflowEngineTestTrait;

    /**
     * @var string
     */
    protected $uri = 'backend/mageos_workflows/workflow/versions';

    /**
     * @var string
     */
    protected $resource = 'MageOS_Workflows::view';

    /**
     * @inheritDoc
     */
    public function testAclHasAccess()
    {
        $id = (int) $this->createWorkflow(['name' => 'New', 'definition' => $this->wait('P1D')])->getWorkflowId();
        $this->getRequest()->setParams(['workflow_id' => $id]);
        $this->dispatch($this->uri);
        $answer = json_decode((string) $this->getResponse()->getBody(), true);

        self::assertSame([[], 1], [$answer['drafts'], count($answer['versions'])]);
    }

    public function testEveryOpenEditorLeavesTheDraftFromBefore(): void
    {
        $id = $this->saveDraft(null, 'first', 'P1D');
        foreach (range(2, 13) as $number) {
            $this->saveDraft($id, 'session ' . $number, 'P' . $number . 'D');
            $this->saveDraft($id, 'session ' . $number, 'P' . (100 + $number) . 'D');
        }
        $drafts = $this->om()->create(VersionHistory::class)->getDrafts($id);

        self::assertCount(10, $drafts, 'The newest ones');
        self::assertSame(['id', 'createdAt', 'author', 'summary'], array_keys($drafts[0]));
        self::assertSame('Wait 112 days: How long', $drafts[0]['summary']);
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $drafts[0]['createdAt']);
        self::assertGreaterThan($drafts[1]['id'], $drafts[0]['id']);
    }

    public function testAnEarlierDraftComesBackAndTheCurrentOneIsKept(): void
    {
        $lifecycle = $this->om()->get(WorkflowLifecycle::class);
        $id = $lifecycle->create($this->fields('P1D'), null, 'first');
        $lifecycle->saveDraft($id, $this->fields('P2D'), session: 'second');
        $history = $this->om()->get(VersionHistory::class);

        $answer = $this->post('restoreVersion', [
            'workflow_id' => $id,
            'draft_id' => $history->getDrafts($id)[0]['id'],
        ]);

        self::assertTrue($answer['ok'] ?? false, (string) json_encode($answer));
        self::assertSame(['P1D', 'P2D'], array_map(
            static fn (array $fields): string
                => json_decode($fields['definition'], true)['steps']['w']['config']['duration'],
            [
                $lifecycle->getEditableFields($this->reloadWorkflow($id)),
                $history->getDraftFields($id, $history->getDrafts($id)[0]['id']),
            ]
        ));
    }

    private function saveDraft(?int $id, string $session, string $duration): int
    {
        $answer = $this->post(
            'saveJson',
            array_filter(['workflow_id' => $id]) + ['session' => $session] + $this->fields($duration)
        );
        return (int) $answer['workflow']['id'];
    }

    /**
     * @return array<string, string>
     */
    private function fields(string $duration): array
    {
        return [
            'name' => 'Wait',
            'trigger_type' => 'manual',
            'entity_type' => 'sales_order',
            'definition' => (string) json_encode($this->wait($duration)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function wait(string $duration): array
    {
        return ['schema' => 5, 'entry' => 'w', 'steps' => [
            'w' => ['type' => 'delay', 'config' => ['duration' => $duration], 'next' => null],
        ]];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function post(string $action, array $params): array
    {
        $this->resetRequest();
        $this->_response = null;
        $this->getRequest()->setMethod('POST');
        $this->getRequest()->setPostValue($params);
        $this->dispatch('backend/mageos_workflows/workflow/' . $action);

        return (array) json_decode((string) $this->getResponse()->getBody(), true);
    }
}

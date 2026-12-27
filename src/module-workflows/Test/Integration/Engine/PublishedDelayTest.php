<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Integration\Engine;

use MageOS\Workflows\Api\Data\WorkflowExecutionInterface as Run;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Cron\ResumeSweeper;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Execution\PublishedDelay;
use MageOS\Workflows\Model\Execution\RunControl;
use MageOS\Workflows\Model\Execution\RunHistory;
use MageOS\Workflows\Model\Lifecycle\WorkflowFields;
use MageOS\Workflows\Model\Queue\ExecuteConsumer;
use MageOS\Workflows\Model\Queue\ResumeConsumer;
use MageOS\Workflows\Model\ResourceModel\WorkflowDraft;
use MageOS\Workflows\Test\Integration\_files\RecordingPublisher;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;
use PHPUnit\Framework\TestCase;

/**
 * @magentoDbIsolation enabled
 * @magentoDataFixture Magento/Sales/_files/order.php
 */
class PublishedDelayTest extends TestCase
{
    use WorkflowEngineTestTrait;

    public function testOnlyFollowingDelaysRetireLookupsAndTotalsEvenOnTheSameVersion(): void
    {
        foreach ([true, false] as $follow) {
            $graph = $this->definition('finish', $follow);
            $lookup = ['type' => 'action', 'action' => 'data.find_orders', 'config' => ['limit' => 1]];
            $graph['steps']['start']['next'] = 'old';
            $graph['steps']['old'] = $lookup + ['next' => 'count'];
            $graph['steps']['count'] = [
                'type' => 'action', 'action' => 'flow.count', 'config' => ['list' => 'steps.old.items'], 'next' => 'hold',
            ];
            $graph['steps']['hold']['next'] = 'fresh';
            $graph['steps']['fresh'] = $lookup + ['next' => 'finish'];
            $graph['steps']['finish']['config']['message'] = 'Now {{ steps.fresh.count }}';
            $workflow = $this->createWorkflow(['definition' => $graph]);
            $id = $this->start($workflow);
            $before = json_decode($this->reloadExecution($id)->getContext(), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(1, $before['steps']['count']['count']);
            self::assertCount(1, $before['steps']['old']['items']);
            $this->claim($id);
            $this->deliver($id);
            $this->deliver($id);
            $run = $this->reloadExecution($id);
            self::assertSame(Run::STATUS_COMPLETE, $run->getStatus());
            $after = json_decode($run->getContext(), true, 512, JSON_THROW_ON_ERROR)['steps'];
            self::assertSame(!$follow, isset($after['old']));
            self::assertSame(!$follow, isset($after['count']));
            self::assertSame('once', $after['start']['message']);
            self::assertSame('Now ' . $after['fresh']['count'], $after['finish']['message']);
            self::assertSame(['start', 'old', 'count', 'hold', 'fresh', 'finish'], $this->stepKeys($id));
            $history = json_decode($this->stepRows($id)[2]['result'], true, 512, JSON_THROW_ON_ERROR);
            self::assertSame(1, $history['output']['count']);
        }
    }

    public function testTheLastPublicationWinsWithoutRepeatingEarlierStepsOrUsingTheDraft(): void
    {
        [$workflow, $id] = $this->park();
        $old = $workflow->getVersion();
        $this->publish($workflow, 'middle');
        $this->claim($id);
        $this->publish($workflow, 'published');
        $fields = $this->om()->get(WorkflowFields::class)->read($workflow);
        $fields['definition'] = json_encode($this->definition('draft'), JSON_THROW_ON_ERROR);
        $this->om()->get(WorkflowDraft::class)->save(
            (int) $workflow->getWorkflowId(), $fields, $workflow->getVersion(), gmdate('Y-m-d H:i:s'), 'editor'
        );
        $this->deliver($id);
        $this->deliver($id);
        $run = $this->reloadExecution($id);
        self::assertSame(Run::STATUS_COMPLETE, $run->getStatus());
        self::assertSame(['start', 'hold', 'published'], $this->stepKeys($id));
        self::assertSame($old + 2, $run->getWorkflowVersion());
        self::assertSame($workflow->getDefinition(), $run->getDefinitionSnapshot());
        $context = json_decode($run->getContext(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($old + 2, $context['workflow']['version']);
        self::assertSame($workflow->getName(), $context['workflow']['name']);
        self::assertSame('published', $context['steps']['published']['message']);
        $result = json_decode($this->stepRows($id)[1]['result'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['from_version' => $old, 'to_version' => $old + 2], $result);
    }

    public function testAWorkerThatReadTheRunJustBeforeCancellationCannotAdoptAPublication(): void
    {
        [$workflow, $id] = $this->park();
        $this->claim($id);
        $stale = $this->reloadExecution($id);
        $this->publish($workflow, 'published');
        $this->off($workflow);
        $this->save($workflow->setStatus(WorkflowInterface::STATUS_ENABLED));

        $definition = Definition::fromJson($stale->getDefinitionSnapshot());
        self::assertFalse($this->om()->get(PublishedDelay::class)->prepare($stale, $definition, 'hold'));
        self::assertSame('original', $stale->getCurrentStep());
        $this->assertCancelled($id);
    }

    public function testAnUneditedPublicationResumesWithoutReportingAVersionChange(): void
    {
        [, $id] = $this->park();
        $this->claim($id);
        $this->deliver($id);
        $this->deliver($id);
        self::assertSame(['start', 'hold', 'original'], $this->stepKeys($id));
        self::assertNull($this->stepRows($id)[1]['result']);
        self::assertNull($this->reloadExecution($id)->getWaitingFor());
    }

    public function testTheOriginalSettingControlsAlreadyParkedRuns(): void
    {
        [$workflow, $id] = $this->park(false);
        $version = $workflow->getVersion();
        $this->publish($workflow, 'published');
        $this->off($workflow);
        self::assertSame(Run::STATUS_WAITING, $this->reloadExecution($id)->getStatus());
        $this->claim($id);
        $this->deliver($id);
        self::assertSame(['start', 'hold', 'original'], $this->stepKeys($id));
        self::assertSame($version, $this->reloadExecution($id)->getWorkflowVersion());
    }

    public function testTurningOffAndOnEndsOptedInRunsEvenIfAlreadyClaimed(): void
    {
        [$workflow, $id] = $this->park();
        $claimed = $this->start($workflow);
        $this->claim($claimed);
        $runs = $this->om()->get(RunControl::class);
        $workflowId = (int) $workflow->getWorkflowId();
        self::assertSame(['going' => 2, 'retrying' => 0], $runs->countOpen($workflowId));
        self::assertSame(2, $runs->countUnfinished($workflowId)['following']);
        $this->off($workflow);
        $this->save($workflow->setStatus(WorkflowInterface::STATUS_ENABLED));
        foreach ([$id, $claimed] as $run) {
            $this->assertCancelled($run);
            $this->deliver($run);
            $this->assertCancelled($run);
        }
    }

    public function testDeleteClosesWaitingStepsEvenAfterTheQueueClaim(): void
    {
        [$workflow, $id] = $this->park();
        $this->claim($id);
        $this->om()->get(WorkflowRepositoryInterface::class)->delete($workflow);
        $this->assertCancelled($id);
        $this->deliver($id);
        $this->assertCancelled($id);
    }

    public function testAChangedEarlierStepCannotRouteAnExistingOrderIntoANewPath(): void
    {
        [$workflow, $id] = $this->park();
        $new = $this->definition('other');
        $new['steps']['start']['config']['message'] = 'another start';
        $this->save($workflow->setDefinition(json_encode($new, JSON_THROW_ON_ERROR)));
        $this->claim($id);
        $this->deliver($id);
        $this->assertCancelled($id);
    }

    public function testRemovedDelayAndChangedWebsitesDoNotFallThroughToTheOldAction(): void
    {
        [$workflow, $id] = $this->park();
        $new = $this->definition('replacement');
        unset($new['steps']['hold']);
        $new['steps']['start']['next'] = 'replacement';
        $this->save($workflow->setDefinition(json_encode($new, JSON_THROW_ON_ERROR)));
        $this->claim($id);
        $this->deliver($id);
        $this->assertCancelled($id);

        [$workflow, $id] = $this->park();
        $this->save($workflow->setWebsiteIds([1]));
        $this->claim($id);
        $this->deliver($id);
        $this->assertCancelled($id);
    }

    public function testAChangedTailMayBeEmptyOrExtendAPreviouslyFinalDelay(): void
    {
        [$workflow, $id] = $this->park();
        $end = $this->definition(null);
        $this->save($workflow->setDefinition(json_encode($end, JSON_THROW_ON_ERROR)));
        $this->claim($id);
        $this->deliver($id);
        self::assertSame(Run::STATUS_COMPLETE, $this->reloadExecution($id)->getStatus());
        self::assertSame(['start', 'hold'], $this->stepKeys($id));
        $id = $this->start($workflow);
        $this->publish($workflow, 'appended');
        $this->claim($id);
        $this->deliver($id);
        self::assertSame(['start', 'hold', 'appended'], $this->stepKeys($id));
    }

    /** @return array{WorkflowInterface, int} */
    private function park(bool $follow = true): array
    {
        $workflow = $this->createWorkflow([
            'name' => 'Published changes ' . uniqid(),
            'definition' => $this->definition('original', $follow),
        ]);
        return [$workflow, $this->start($workflow)];
    }

    private function start(WorkflowInterface $workflow): int
    {
        $execution = $this->seedExecution(
            (int) $workflow->getWorkflowId(), $workflow->getDefinition(),
            (int) $this->seededOrder()->getId(), 1, [], $workflow->getVersion()
        );
        $id = (int) $execution->getExecutionId();
        $this->om()->get(ExecuteConsumer::class)->process((string) $id);
        self::assertSame(Run::STATUS_WAITING, $this->reloadExecution($id)->getStatus());
        return $id;
    }

    private function claim(int $id): void
    {
        $this->rewindTimestamp('mageos_workflow_execution_step', 'resume_at', $this->gmPast(120), 'execution_id', $id);
        $recorder = new RecordingPublisher();
        $this->om()->create(ResumeSweeper::class, ['publisher' => $recorder])->execute();
        self::assertContains((string) $id, $recorder->messagesFor(ResumeSweeper::TOPIC_RESUME));
        self::assertSame(Run::STATUS_PENDING, $this->reloadExecution($id)->getStatus());
    }

    private function deliver(int $id): void
    {
        $this->om()->get(ResumeConsumer::class)->process((string) $id);
    }

    private function assertCancelled(int $id): void
    {
        $run = $this->reloadExecution($id);
        self::assertSame(Run::STATUS_CANCELLED, $run->getStatus());
        self::assertNotNull($run->getCompletedAt());
        self::assertSame(['start' => 'complete', 'hold' => 'skipped'], $this->stepStatuses($id));
        $events = $this->om()->get(RunHistory::class)->get([$id])[$id];
        self::assertCount(1, $events);
        self::assertSame(RunHistory::CANCELLED, $events[0]['type']);
        self::assertNotEmpty($events[0]['message']);
    }

    private function publish(WorkflowInterface $workflow, string $next): void
    {
        $definition = $this->definition($next);
        $workflow->setName('Revision ' . $next . ' ' . $workflow->getWorkflowId());
        $this->save($workflow->setDefinition(json_encode($definition, JSON_THROW_ON_ERROR)));
    }

    private function off(WorkflowInterface $workflow): void
    {
        $this->save($workflow->setStatus(WorkflowInterface::STATUS_DISABLED));
    }

    private function save(WorkflowInterface $workflow): void
    {
        $this->om()->get(WorkflowRepositoryInterface::class)->save($workflow);
    }

    /** @return array<string, mixed> */
    private function definition(?string $next, bool $follow = true): array
    {
        $steps = [
            'start' => ['type' => 'action', 'action' => 'flow.log', 'config' => ['message' => 'once'], 'next' => 'hold'],
            'hold' => ['type' => 'delay', 'config' => ['duration' => 'PT1H', 'follow_changes' => $follow], 'next' => $next],
        ];
        if ($next !== null) {
            $steps[$next] = ['type' => 'action', 'action' => 'flow.log', 'config' => ['message' => $next], 'next' => null];
        }
        return ['schema' => 5, 'entry' => 'start', 'steps' => $steps];
    }
}

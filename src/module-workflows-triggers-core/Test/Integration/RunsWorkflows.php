<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTriggersCore\Test\Integration;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use Magento\Framework\MessageQueue\PublisherInterface;
use Magento\Framework\Model\CallbackPool;
use Magento\Framework\Module\Manager;
use Magento\Framework\ObjectManager\ConfigInterface;
use MageOS\AsyncEvents\Model\AsyncEventTriggerHandler;
use MageOS\Workflows\Model\Engine\Dispatcher;
use MageOS\Workflows\Model\Queue\ExecuteConsumer;
use MageOS\Workflows\Model\Queue\ResumeConsumer;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;
use Psr\Http\Message\RequestInterface;

/**
 * The whole way from a change in the shop to the finished run, in one process: what the shop sends to the queue
 * waits in $this->queue until work() does what the consumers do. For tests with @magentoAppIsolation and
 * @magentoAppArea adminhtml. In the global area, objects of the fixtures would still use the real queue.
 */
trait RunsWorkflows
{
    use WorkflowEngineTestTrait;

    /** @var PublisherInterface&object{messages: array<int, array{string, mixed}>} topic and message */
    private PublisherInterface $queue;

    private function holdQueue(): void
    {
        $this->queue = new class implements PublisherInterface {
            /** @var array<int, array{string, mixed}> */
            public array $messages = [];

            public function publish($topicName, $data)
            {
                $this->messages[] = [$topicName, $data];
            }
        };
        $this->om()->addSharedInstance(
            $this->queue,
            $this->om()->get(ConfigInterface::class)->getPreference(PublisherInterface::class)
        );
        // What the fixtures did is no news
        CallbackPool::clear(spl_object_hash($this->db()));
    }

    /**
     * For packages that work with a module a shop doesn't need to have
     */
    private function needsModule(string $module): void
    {
        if (!$this->om()->get(Manager::class)->isEnabled($module)) {
            self::markTestSkipped('Needs the module ' . $module);
        }
    }

    /**
     * Before anything else: services on the internet give these answers, one after the other
     *
     * @param array<int, array{request: RequestInterface}> $sent gets what was sent
     */
    private function replaceHttpClient(MockHandler $answers, array &$sent): void
    {
        $handler = HandlerStack::create($answers);
        $handler->push(Middleware::history($sent));
        $this->om()->addSharedInstance(new Client(['handler' => $handler]), Client::class);
    }

    /**
     * What the consumers do, until nothing is left
     */
    private function work(bool $eventsFirst = false): void
    {
        $this->commit();
        $count = 0;
        while ($this->queue->messages !== []) {
            self::assertLessThan(400, $count++, 'It never ends');
            $messages = $this->queue->messages;
            $isEvent = static fn (array $message): bool => $message[0] === 'event.trigger';
            $next = array_key_first(
                array_filter($messages, static fn (array $message): bool => $isEvent($message) === $eventsFirst)
                    ?: $messages
            );
            [$topic, $data] = $messages[$next];
            unset($messages[$next]);
            $this->queue->messages = array_values($messages);
            match ($topic) {
                Dispatcher::TOPIC_EXECUTE => $this->om()->get(ExecuteConsumer::class)->process((string) $data),
                Dispatcher::TOPIC_RESUME => $this->om()->get(ResumeConsumer::class)->process((string) $data),
                'event.trigger' => $this->om()->get(AsyncEventTriggerHandler::class)->process($data),
                default => null,
            };
            $this->commit();
        }
    }

    /**
     * What Magento does after a commit. The transaction around a test never gets there.
     */
    private function commit(): void
    {
        $connection = spl_object_hash($this->db());
        while (($callbacks = CallbackPool::get($connection)) !== []) {
            array_map(static fn (callable $callback) => $callback(), $callbacks);
        }
    }

    /**
     * A workflow that is on, with one step after the other
     *
     * @param array<int, array{0: string, 1?: array<string, mixed>}> $steps action and its settings
     */
    private function workflow(string $event, string $entityType, array $steps, ?string $conditions = null): int
    {
        $definition = ['schema' => 5, 'entry' => 's1', 'steps' => []];
        foreach ($steps as $index => $step) {
            $definition['steps']['s' . ($index + 1)] = [
                'type' => 'action',
                'action' => $step[0],
                'config' => $step[1] ?? [],
                'next' => isset($steps[$index + 1]) ? 's' . ($index + 2) : null,
            ];
        }
        return (int) $this->createWorkflow([
            'triggerRef' => $event,
            'entityType' => $entityType,
            'definition' => $definition,
            'conditions' => $conditions,
        ])->getWorkflowId();
    }

    /**
     * A tree with one condition
     *
     * @param string $namespace of the classes Combine and Attribute or Field
     */
    private function condition(string $namespace, string $attribute, string $operator, string $value): string
    {
        $leaf = class_exists($namespace . '\Attribute') ? '\Attribute' : '\Field';
        return (string) json_encode([
            'type' => $namespace . '\Combine',
            'aggregator' => 'all',
            'value' => '1',
            'conditions' => [
                ['type' => $namespace . $leaf, 'attribute' => $attribute, 'operator' => $operator, 'value' => $value],
            ],
        ]);
    }

    /**
     * @return array<int, array{id: int, entity: int, status: string, steps: string[], error: string,
     *     trigger: array<string, mixed>, output: array<string, mixed>}> oldest first. "output" is the one of the
     *     last step.
     */
    private function runs(int $workflowId): array
    {
        $rows = $this->db()->fetchAll(
            $this->db()->select()
                ->from($this->table('mageos_workflow_execution'))
                ->where('workflow_id = ?', $workflowId)
                ->order('execution_id')
        );
        return array_map(function (array $row): array {
            $steps = $this->stepRows((int) $row['execution_id']);
            $context = (array) json_decode((string) $row['context'], true);
            return [
                'id' => (int) $row['execution_id'],
                'entity' => (int) $row['entity_id'],
                'status' => (string) $row['status'],
                'steps' => array_map($this->getStepStatus(...), $steps),
                'error' => implode(' ', array_filter(array_column($steps, 'error'))),
                'trigger' => (array) ($context['trigger'] ?? []),
                'output' => (array) ($context['steps'][end($steps)['step_key'] ?? ''] ?? []),
            ];
        }, $rows);
    }

    /**
     * Status of a step, or "skipped" for one that had nothing to do
     *
     * @param array<string, mixed> $step
     */
    private function getStepStatus(array $step): string
    {
        $result = (array) json_decode((string) $step['result'], true);
        return ($result['status'] ?? null) === 'skipped' ? 'skipped' : (string) $step['status'];
    }

    /**
     * The only run of a workflow
     *
     * @return array{id: int, entity: int, status: string, steps: string[], error: string,
     *     trigger: array<string, mixed>, output: array<string, mixed>}
     */
    private function onlyRun(int $workflowId): array
    {
        $runs = $this->runs($workflowId);
        self::assertCount(1, $runs, (string) json_encode($runs));
        return $runs[0];
    }

    /**
     * How the only run of a workflow went
     *
     * @return array{0: string, 1: string[]} status of the run and of each step
     */
    private function outcome(int $workflowId): array
    {
        $run = $this->onlyRun($workflowId);
        return [$run['status'], $run['steps']];
    }
}

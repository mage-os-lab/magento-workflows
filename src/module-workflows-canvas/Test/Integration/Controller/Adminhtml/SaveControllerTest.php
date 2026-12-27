<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCanvas\Test\Integration\Controller\Adminhtml;

use Magento\Framework\Api\SearchCriteriaBuilder;
use Magento\TestFramework\TestCase\AbstractBackendController;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Lifecycle\IncompleteWorkflowException;
use MageOS\Workflows\Model\Lifecycle\WorkflowLifecycle;

/**
 * What the editor posts is stored, and comes back the way it was sent. The
 * fields are those of Api::save() in app/src/flow/api.ts.
 *
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class SaveControllerTest extends AbstractBackendController
{
    /**
     * @var string
     */
    protected $uri = 'backend/mageos_workflows/workflow/saveJson';

    /**
     * @var string
     */
    protected $resource = 'MageOS_Workflows::manage';

    /**
     * @var string
     */
    protected $httpMethod = 'POST';

    public function testStoresANewWorkflowAsADraftThatIsOff(): void
    {
        $definition = [
            'schema' => Definition::SCHEMA_VERSION,
            'entry' => 's1',
            'steps' => [
                's1' => [
                    'type' => 'action',
                    'action' => 'order.add_comment',
                    'config' => ['comment' => 'saved from the editor'],
                    'next' => null,
                ],
            ],
        ];

        $answer = $this->save((string) json_encode($definition, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));

        $this->assertTrue($answer['ok']);
        $this->assertTrue($answer['workflow']['hasDraft']);
        $saved = $this->saved();
        $this->assertCount(1, $saved);
        $this->assertSame((int) $saved[0]->getWorkflowId(), $answer['workflow']['id']);
        $this->assertSame(WorkflowInterface::STATUS_DISABLED, (int) $saved[0]->getStatus());
        $fields = $this->_objectManager->get(WorkflowLifecycle::class)->getEditableFields($saved[0]);
        // The order of the keys may differ
        $this->assertEqualsCanonicalizing($definition, json_decode((string) $fields['definition'], true));
    }

    public function testAnOverlongPathCanBeSavedButCannotBeTurnedOn(): void
    {
        $definition = $this->withFollowingWait('P32D');
        $answer = $this->save(json_encode($definition, JSON_THROW_ON_ERROR));
        self::assertTrue($answer['ok']);
        $lifecycle = $this->_objectManager->get(WorkflowLifecycle::class);
        $id = (int) $answer['workflow']['id'];
        try {
            $lifecycle->apply($id, true);
            self::fail('An overlong path was enabled.');
        } catch (IncompleteWorkflowException $error) {
            $found = array_filter($error->getMessages(), static fn ($m) => $m->getCode() === 'WAIT_PATH_TOO_LONG');
            self::assertCount(1, $found);
            self::assertSame('follow', reset($found)->getStepKey());
        }
        $stored = $this->saved()[0];
        self::assertSame(WorkflowInterface::STATUS_DISABLED, (int) $stored->getStatus());
        $draft = $lifecycle->getEditableFields($stored);
        self::assertSame('P32D', json_decode($draft['definition'], true)['steps']['follow']['config']['duration']);
    }

    public function testAPathAtTheLimitCanBeTurnedOn(): void
    {
        $answer = $this->save(json_encode($this->withFollowingWait('P31D'), JSON_THROW_ON_ERROR));
        self::assertTrue($answer['ok']);
        $this->_objectManager->get(WorkflowLifecycle::class)->apply((int) $answer['workflow']['id'], true);
        self::assertSame(WorkflowInterface::STATUS_ENABLED, (int) $this->saved()[0]->getStatus());
    }

    /** @return array<string, mixed> */
    private function withFollowingWait(string $duration): array
    {
        return [
            'schema' => Definition::SCHEMA_VERSION, 'entry' => 'start',
            'steps' => [
                'start' => ['type' => 'delay', 'config' => ['duration' => 'P60D'], 'next' => 'follow'],
                'follow' => [
                    'type' => 'delay', 'config' => ['duration' => $duration, 'follow_changes' => true], 'next' => 'log',
                ],
                'log' => ['type' => 'action', 'action' => 'flow.log', 'config' => ['message' => 'Remind the team']],
            ],
        ];
    }

    public function testStoresNothingThatCannotBeRead(): void
    {
        $answer = $this->save('{"schema":1,"entry":"s1",');

        $this->assertSame(400, $this->getResponse()->getHttpResponseCode());
        $this->assertNotEmpty($answer['error']);
        $this->assertSame([], $this->saved());
    }

    /**
     * @return array<string, mixed>
     */
    private function save(string $definition): array
    {
        $this->getRequest()->setMethod('POST')->setPostValue([
            'name' => 'Saved from the editor',
            'entity_type' => 'sales_order',
            'trigger_type' => WorkflowInterface::TRIGGER_TYPE_EVENT,
            'trigger_ref' => 'sales.order.created',
            'conditions_serialized' => '',
            'definition' => $definition,
            'loop_guard_depth' => '1',
            'fan_out_relation' => '',
            'fan_out_cap' => '',
        ]);
        $this->dispatch($this->uri);

        return (array) json_decode((string) $this->getResponse()->getBody(), true);
    }

    /**
     * @return WorkflowInterface[]
     */
    private function saved(): array
    {
        $searchCriteria = $this->_objectManager->create(SearchCriteriaBuilder::class)
            ->addFilter('name', 'Saved from the editor')
            ->create();

        return array_values(
            $this->_objectManager->get(WorkflowRepositoryInterface::class)->getList($searchCriteria)->getItems()
        );
    }
}

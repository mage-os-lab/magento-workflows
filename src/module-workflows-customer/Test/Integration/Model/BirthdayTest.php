<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCustomer\Test\Integration\Model;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\AsyncEvents\Service\AsyncEvent\EventDispatcher;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\Lookup\TriggerRecordsPool;
use MageOS\WorkflowsCustomer\Model\BirthdayDetector;
use MageOS\WorkflowsTriggersCore\Test\Integration\RecordsEvents;
use PHPUnit\Framework\TestCase;

/**
 * Each workflow decides how many days before the birthday it starts
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 * @magentoAppIsolation enabled
 * @magentoDataFixture Magento/Customer/_files/customer.php
 */
class BirthdayTest extends TestCase
{
    use RecordsEvents;

    private const EVENT = 'customer.birthday_upcoming';

    protected function setUp(): void
    {
        $this->recordEvents();
    }

    public function testEachWorkflowGetsItsOwnDays(): void
    {
        $shop = $this->workflow([]);
        $twoWeeks = $this->workflow(['days_until_birthday' => '14']);

        $this->setBirthday('+14 days');
        $this->detect();
        $this->detect();
        $this->assertSame([14], array_column($this->queue->events, 'days_until_birthday'));
        $this->assertSame([$twoWeeks], $this->getStarted());

        // A week later
        $this->queue->events = [];
        $this->setBirthday('+7 days');
        $this->detect();
        $this->assertSame([7], array_column($this->queue->events, 'days_until_birthday'));
        $this->assertSame([$shop], $this->getStarted());
    }

    public function testATestSaysWhenThereIsNoBirthday(): void
    {
        $pool = Bootstrap::getObjectManager()->get(TriggerRecordsPool::class);
        $this->setBirthday(null);
        $this->assertSame('This customer hasn\'t entered a date of birth.', $pool->getObstacle(self::EVENT, 1));

        $this->connection()->update($this->table('customer_entity'), ['dob' => '1990-05-04'], ['entity_id = ?' => 1]);
        $this->assertNull($pool->getObstacle(self::EVENT, 1));
        $this->assertSame(
            ['Born on May 4, 1990'],
            array_column($pool->search('customer', self::EVENT, 'customer@'), 'hint')
        );
    }

    private function setBirthday(?string $when): void
    {
        $zone = Bootstrap::getObjectManager()->get(TimezoneInterface::class)->getConfigTimezone();
        $dob = $when === null
            ? null
            : '1992-' . (new \DateTimeImmutable('now', new \DateTimeZone($zone)))->modify($when)->format('m-d');
        $this->connection()->update($this->table('customer_entity'), ['dob' => $dob], ['entity_id = ?' => 1]);
    }

    private function detect(): void
    {
        Bootstrap::getObjectManager()->create(BirthdayDetector::class)->execute();
    }

    /**
     * @return int[] workflows that start with the recorded event
     */
    private function getStarted(): array
    {
        $this->connection()->delete($this->table('mageos_workflow_execution'));
        Bootstrap::getObjectManager()->create(EventDispatcher::class)->dispatch(self::EVENT, $this->queue->events[0]);

        return array_map('intval', $this->connection()->fetchCol(
            $this->connection()->select()->from($this->table('mageos_workflow_execution'), 'workflow_id')
        ));
    }

    /**
     * @param array<string, mixed> $config of the start
     */
    private function workflow(array $config): int
    {
        $workflow = Bootstrap::getObjectManager()->create(WorkflowInterface::class);
        $workflow->setName('Test')->setTriggerType(WorkflowInterface::TRIGGER_TYPE_EVENT)->setTriggerRef(self::EVENT)
            ->setEntityType('customer')->setStatus(WorkflowInterface::STATUS_ENABLED)
            ->setDefinition((string) json_encode(['schema' => 5, 'entry' => 'log', 'steps' => [
                'log' => ['type' => 'action', 'action' => 'flow.log', 'config' => ['message' => 'Hi'], 'next' => null],
            ], 'trigger_config' => $config]));

        return (int) Bootstrap::getObjectManager()->get(WorkflowRepositoryInterface::class)->save($workflow)
            ->getWorkflowId();
    }

    private function connection(): \Magento\Framework\DB\Adapter\AdapterInterface
    {
        return Bootstrap::getObjectManager()->get(ResourceConnection::class)->getConnection();
    }

    private function table(string $name): string
    {
        return Bootstrap::getObjectManager()->get(ResourceConnection::class)->getTableName($name);
    }
}

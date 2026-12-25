<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Integration\Lifecycle;

use Magento\Authorization\Model\UserContextInterface;
use Magento\User\Model\User;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Model\Lifecycle\Author;
use MageOS\Workflows\Model\Lifecycle\FormerOwners;
use MageOS\Workflows\Model\WorkflowRepository;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;
use PHPUnit\Framework\TestCase;

/**
 * A workflow keeps running when the person who turned it on leaves. The health check says so.
 *
 * @magentoDbIsolation enabled
 */
class FormerOwnersTest extends TestCase
{
    use WorkflowEngineTestTrait;

    private User $anna;

    protected function setUp(): void
    {
        $this->db()->delete($this->table('mageos_workflow'));
        $this->anna = $this->createUser('anna');
    }

    public function testKnowsWhoTurnedAWorkflowOnLast(): void
    {
        $id = $this->turnedOnBy($this->anna, 'Big orders');
        self::assertSame(['anna', (string) $this->anna->getId()], $this->ownerOf($id));

        // Any other change keeps the owner
        $ben = $this->createUser('ben');
        $repository = $this->repositoryOf($ben);
        $workflow = $repository->getById($id);
        $workflow->setName('Very big orders');
        $repository->save($workflow);
        self::assertSame('anna', $this->ownerOf($id)[0]);

        foreach ([WorkflowInterface::STATUS_DISABLED, WorkflowInterface::STATUS_ENABLED] as $status) {
            $workflow = $repository->getById($id);
            $workflow->setStatus($status);
            $repository->save($workflow);
        }
        self::assertSame('ben', $this->ownerOf($id)[0]);
    }

    public function testSaysWhenSomeoneHasLeft(): void
    {
        $id = $this->turnedOnBy($this->anna, 'Big orders');
        $this->turnedOnBy($this->createUser('ben'), 'Of someone who is still here');
        self::assertSame([], $this->formerOwners()->getWorkflows());

        $this->anna->setIsActive(0)->save();
        $expected = [['id' => $id, 'name' => 'Big orders', 'owner' => 'anna', 'hasLeft' => true]];
        self::assertSame($expected, $this->formerOwners()->getWorkflows());

        $this->anna->delete();
        self::assertSame($expected, $this->formerOwners()->getWorkflows());
        self::assertSame(
            WorkflowInterface::STATUS_ENABLED,
            $this->om()->create(WorkflowRepository::class)->getById($id)->getStatus(),
            'It belongs to the shop, not to Anna'
        );
    }

    public function testSaysWhenSomeoneLostThePermission(): void
    {
        $id = $this->turnedOnBy($this->anna, 'Big orders');
        $this->db()->update(
            $this->table('authorization_rule'),
            ['resource_id' => 'Magento_Sales::sales'],
            ['role_id = ?' => $this->anna->getRole()->getId()]
        );

        self::assertSame(
            [['id' => $id, 'name' => 'Big orders', 'owner' => 'anna', 'hasLeft' => false]],
            $this->formerOwners()->getWorkflows()
        );
    }

    public function testSomeoneElseCanLookAfterThem(): void
    {
        $id = $this->turnedOnBy($this->anna, 'Big orders');
        $this->anna->delete();
        $ben = $this->createUser('ben');

        self::assertSame(1, $this->formerOwners($ben)->takeOver());
        self::assertSame(['ben', (string) $ben->getId()], $this->ownerOf($id));
        self::assertSame(0, $this->formerOwners($ben)->takeOver());
    }

    private function createUser(string $name): User
    {
        $role = $this->om()->create(\Magento\Authorization\Model\Role::class);
        $role->setName('Role of ' . $name)->setPid(0)->setRoleType('G')->setUserType('2')->save();
        $this->om()->create(\Magento\Authorization\Model\Rules::class)
            ->setRoleId($role->getId())->setResources(['Magento_Backend::all'])->saveRel();
        $user = $this->om()->create(User::class);
        $user->setData([
            'firstname' => $name, 'lastname' => 'Test', 'email' => $name . '@example.com', 'username' => $name,
            'password' => 'Password1234!', 'is_active' => 1, 'role_id' => $role->getId(),
        ])->save();

        return $user;
    }

    private function turnedOnBy(User $user, string $name): int
    {
        $workflow = $this->om()->create(WorkflowInterface::class);
        $workflow->setName($name);
        $workflow->setTriggerType('event');
        $workflow->setTriggerRef('sales.order.created');
        $workflow->setEntityType('sales_order');
        $workflow->setStatus(WorkflowInterface::STATUS_ENABLED);
        $workflow->setDefinition((string) json_encode(['schema' => 1, 'entry' => 'stop', 'steps' => [
            'stop' => ['type' => 'stop'],
        ]]));

        return (int) $this->repositoryOf($user)->save($workflow)->getWorkflowId();
    }

    private function repositoryOf(User $user): WorkflowRepository
    {
        return $this->om()->create(WorkflowRepository::class, ['author' => $this->authorIs($user)]);
    }

    private function formerOwners(?User $user = null): FormerOwners
    {
        return $this->om()->create(
            FormerOwners::class,
            $user === null ? [] : ['author' => $this->authorIs($user)]
        );
    }

    private function authorIs(User $user): Author
    {
        $context = $this->createStub(UserContextInterface::class);
        $context->method('getUserId')->willReturn((int) $user->getId());
        $context->method('getUserType')->willReturn(UserContextInterface::USER_TYPE_ADMIN);

        return $this->om()->create(Author::class, ['userContext' => $context]);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function ownerOf(int $workflowId): array
    {
        return array_values($this->db()->fetchRow(
            'SELECT enabled_by, enabled_by_id FROM ' . $this->table('mageos_workflow') . ' WHERE workflow_id = ?',
            [$workflowId]
        ));
    }
}

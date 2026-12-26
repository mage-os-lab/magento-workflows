<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);


namespace MageOS\WorkflowsWebapi\Test\Integration\Model;

use Magento\Authorization\Model\Role;
use Magento\Authorization\Model\Rules;
use Magento\Authorization\Model\UserContextInterface;
use Magento\Backend\Model\Auth;
use Magento\Framework\AuthorizationInterface;
use Magento\Integration\Api\IntegrationServiceInterface;
use Magento\Integration\Model\Integration;
use Magento\TestFramework\Bootstrap;
use Magento\User\Model\User;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Model\Lifecycle\Author;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;
use MageOS\WorkflowsWebapi\Action\Api\CallApi;
use MageOS\WorkflowsWebapi\Model\ActingIntegration;
use MageOS\WorkflowsWebapi\Model\Integrations;
use MageOS\WorkflowsWebapi\Model\OwnerAccess;
use MageOS\WorkflowsWebapi\Model\OwnerPermissionInterface;
use MageOS\WorkflowsWebapi\Model\Routes;
use PHPUnit\Framework\TestCase;

/**
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class OwnerAccessTest extends TestCase
{
    use WorkflowEngineTestTrait;

    private const ENABLE = 'MageOS_Workflows::enable';
    private const STORES = 'Magento_Backend::store';
    private const ROUTE = 'GET /V1/store/storeViews';

    public function testThePermissionProxyReadsTheCurrentRoleOnlyInsideTheCall(): void
    {
        $role = (int) $this->createManager()->getRoleId();
        $this->grant($role, [self::STORES]);
        $permissions = $this->om()->get(OwnerPermissionInterface\Proxy::class);
        $owner = $this->om()->get(OwnerAccess::class);

        self::assertFalse($permissions->isAllowed(self::STORES));
        self::assertSame('result', $owner->run($role, static function () use ($permissions): string {
            self::assertTrue($permissions->isAllowed(self::STORES));
            self::assertFalse($permissions->isAllowed('Magento_Catalog::products'));
            return 'result';
        }));
        self::assertFalse($permissions->isAllowed(self::STORES));
    }

    /**
     * @magentoDataFixture Magento/Sales/_files/order.php
     */
    public function testADeniedWriteAddsNoCommentAndCanBeRetriedAfterTheRoleIsRestored(): void
    {
        $manager = $this->createManager();
        $workflow = $this->insertWorkflowRow(['enabled_by_id' => $manager->getId()]);
        $order = (int) $this->db()->fetchOne(
            $this->db()->select()->from($this->table('sales_order'), ['entity_id'])
                ->where('increment_id = ?', '100000001')
        );
        $ctx = new ExecutionContext($this->seedExecution($workflow, '{}', $order, 1));
        $action = $this->om()->get(CallApi::class);
        $config = [
            'route' => 'POST /V1/orders/:id/comments',
            'params' => 'id = ' . $order,
            'body' => '{"statusHistory":{"comment":"Checked by the workflow"}}',
            'integration_id' => $this->integration('Add notes', ['Magento_Sales::comment']),
        ];
        $comments = fn (): int => (int) $this->db()->fetchOne(
            $this->db()->select()->from($this->table('sales_order_status_history'), ['COUNT(*)'])
                ->where('parent_id = ?', $order)
                ->where('comment = ?', 'Checked by the workflow')
        );

        self::assertStringContainsString('permission', (string) $action->execute($ctx, $config)->getError());
        self::assertSame(0, $comments());
        $this->grant((int) $manager->getRoleId(), [self::ENABLE, 'Magento_Sales::comment']);
        $result = $action->execute($ctx, $config);
        self::assertTrue($result->isSuccess(), (string) $result->getError());
        self::assertSame('skipped', $action->execute($ctx, $config)->getStatus());
        self::assertSame(1, $comments());
    }

    public function testTheSameConsumerSeesAChangeToAnAdminRoleAndAnInactiveAccount(): void
    {
        $manager = $this->createManager();
        $roleId = (int) $manager->getRoleId();
        $workflow = $this->insertWorkflowRow(
            $this->owner(UserContextInterface::USER_TYPE_ADMIN, (int) $manager->getId())
        );
        $action = $this->om()->get(CallApi::class);
        $config = ['route' => self::ROUTE, 'integration_id' => $this->integration('Read shops', [self::STORES])];
        $ctx = new ExecutionContext($this->seedExecution($workflow, '{}', 0, 1));
        $read = static fn () => $action->execute($ctx, $config);

        $result = $read();
        self::assertTrue($result->isSuccess(), (string) $result->getError());
        self::assertNotEmpty($result->getOutput()['response']);
        $this->grant($roleId, [self::ENABLE]);
        self::assertStringContainsString('permission', (string) $read()->getError());
        $this->grant($roleId, [self::STORES]);
        self::assertStringContainsString('permission', (string) $read()->getError());
        $this->grant($roleId, [self::STORES, self::ENABLE]);
        self::assertTrue($read()->isSuccess());
        $manager->setIsActive(0)->save();
        self::assertStringContainsString('active workflow owner', (string) $read()->getError());
    }

    public function testAnIntegrationCanOwnAWorkflowButNeitherIntegrationMayBeInactive(): void
    {
        $owner = $this->integration('Activated workflows', [self::ENABLE, self::STORES]);
        $caller = $this->integration('Read stores', [self::STORES]);
        $author = $this->owner(UserContextInterface::USER_TYPE_INTEGRATION, $owner);
        self::assertNull($author['enabled_by_id']);
        self::assertSame($owner, $author['enabled_by_integration_id']);
        $workflow = $this->insertWorkflowRow($author);
        $ctx = new ExecutionContext($this->seedExecution($workflow, '{}', 0, 1));
        $action = $this->om()->get(CallApi::class);
        $config = ['route' => self::ROUTE, 'integration_id' => $caller];
        $result = $action->execute($ctx, $config);
        self::assertTrue($result->isSuccess(), (string) $result->getError());
        $this->deactivate($owner);
        self::assertStringContainsString('active workflow owner', (string) $action->execute($ctx, $config)->getError());
        $this->deactivate($caller);
        self::assertNull($this->om()->get(Integrations::class)->getActiveName($caller));
        self::assertStringContainsString('integration', (string) $action->execute($ctx, $config)->getError());
    }

    public function testPreviewOfAnUnownedWorkflowIsSafeButALiveCallRequiresAnOwner(): void
    {
        $workflow = $this->insertWorkflowRow(['enabled_by' => Author::SYSTEM]);
        $action = $this->om()->get(CallApi::class);
        $ctx = new ExecutionContext($this->seedExecution($workflow, '{}', 0, 1));
        $config = ['route' => self::ROUTE, 'integration_id' => $this->integration('Read only', [self::STORES])];

        self::assertTrue($action->simulate($ctx, $config)->isSuccess());
        self::assertStringContainsString('active workflow owner', (string) $action->execute($ctx, $config)->getError());
    }

    public function testServiceChecksNeedBothRolesAndTheAdminSessionSurvivesAnException(): void
    {
        $this->om()->get(Auth::class)->login(Bootstrap::ADMIN_NAME, Bootstrap::ADMIN_PASSWORD);
        $manager = $this->createManager();
        $workflow = $this->insertWorkflowRow(['enabled_by_id' => $manager->getId()]);
        $caller = $this->integration('Shop settings', [self::STORES, 'Magento_Catalog::products']);
        $auth = $this->om()->get(AuthorizationInterface::class);
        $acting = $this->om()->get(ActingIntegration::class);
        $owner = $this->om()->get(OwnerAccess::class);
        $roleId = $owner->check($workflow, $this->om()->get(Routes::class)->get(self::ROUTE));

        try {
            $owner->run($roleId, static function () use ($auth, $acting, $caller): void {
                $acting->run($caller, static function () use ($auth): void {
                    self::assertTrue($auth->isAllowed(self::STORES));
                    self::assertFalse($auth->isAllowed(self::ENABLE));
                    self::assertFalse($auth->isAllowed('Magento_Catalog::products'));
                    throw new \RuntimeException('Service failed');
                });
            });
            self::fail('Expected the service exception.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Service failed', $exception->getMessage());
        }

        self::assertNull($acting->getId());
        self::assertFalse($owner->isAllowed(self::STORES));
        self::assertTrue($auth->isAllowed(self::ENABLE));
        self::assertTrue($auth->isAllowed('Magento_Catalog::products'));
    }

    /**
     * @return array<string, int|string|null>
     */
    private function owner(int $type, int $userId): array
    {
        $context = $this->createStub(UserContextInterface::class);
        $context->method('getUserId')->willReturn($userId);
        $context->method('getUserType')->willReturn($type);
        return $this->om()->create(Author::class, ['userContext' => $context])->getOwnerData();
    }

    private function createManager(): User
    {
        $role = $this->om()->create(Role::class);
        $role->setName('Workflow manager')->setPid(0)->setRoleType('G')->setUserType('2')->save();
        $this->grant((int) $role->getId(), [self::ENABLE, self::STORES]);
        $user = $this->om()->create(User::class);
        $user->setData([
            'firstname' => 'Shop', 'lastname' => 'Manager', 'email' => 'manager@example.com',
            'username' => 'workflow_manager', 'password' => bin2hex(random_bytes(16)) . 'H1!',
            'is_active' => 1, 'role_id' => $role->getId(),
        ])->save();
        return $user;
    }

    /**
     * @param int $roleId
     * @param string[] $resources
     */
    private function grant(int $roleId, array $resources): void
    {
        $this->om()->create(Rules::class)->setRoleId($roleId)->setResources($resources)->saveRel();
    }

    /**
     * @param string $name
     * @param string[] $resources
     */
    private function integration(string $name, array $resources): int
    {
        return (int) $this->om()->get(IntegrationServiceInterface::class)->create([
            'name' => $name, 'status' => Integration::STATUS_ACTIVE, 'all_resources' => 0, 'resource' => $resources,
        ])->getId();
    }

    private function deactivate(int $integrationId): void
    {
        $this->db()->update(
            $this->table('integration'),
            ['status' => Integration::STATUS_INACTIVE],
            ['integration_id = ?' => $integrationId]
        );
    }
}

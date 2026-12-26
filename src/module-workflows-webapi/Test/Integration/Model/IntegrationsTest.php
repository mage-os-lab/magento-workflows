<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsWebapi\Test\Integration\Model;

use Magento\Backend\Model\Auth;
use Magento\Framework\AuthorizationInterface;
use Magento\Integration\Api\IntegrationServiceInterface;
use Magento\TestFramework\Bootstrap as TestBootstrap;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\WorkflowsWebapi\Model\Integrations;
use PHPUnit\Framework\TestCase;

/**
 * Newer versions of Magento only load the rules of one role at a time, so the
 * permissions of an integration and of the person who is logged in must not mix.
 *
 * @magentoAppArea adminhtml
 * @magentoDbIsolation enabled
 */
class IntegrationsTest extends TestCase
{
    public function testPermissionsOfAPersonAndOfIntegrationsDontMix(): void
    {
        $objectManager = Bootstrap::getObjectManager();
        $objectManager->get(Auth::class)->login(TestBootstrap::ADMIN_NAME, TestBootstrap::ADMIN_PASSWORD);
        $service = $objectManager->get(IntegrationServiceInterface::class);
        $everything = (int) $service->create(['name' => 'Everything', 'status' => 1, 'all_resources' => 1])->getId();
        $orders = (int) $service->create([
            'name' => 'Orders', 'status' => 1, 'all_resources' => 0, 'resource' => ['Magento_Sales::actions_view'],
        ])->getId();
        $integrations = $objectManager->create(Integrations::class);
        $person = $objectManager->get(AuthorizationInterface::class);

        for ($i = 0; $i < 2; $i++) {
            self::assertTrue($person->isAllowed('MageOS_Workflows::manage'));
            self::assertTrue($integrations->hasFullAccess($everything));
            self::assertFalse($integrations->hasFullAccess($orders));
            self::assertTrue($integrations->isAllowed($orders, ['Magento_Sales::actions_view']));
        }
    }
}

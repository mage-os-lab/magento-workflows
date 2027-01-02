<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsWebapi\Test\Unit\Model\Validation;

use Magento\Framework\AuthorizationInterface;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\Workflows\Model\Validation\ValidationSubject;
use MageOS\WorkflowsWebapi\Model\Routes;
use MageOS\WorkflowsWebapi\Model\Validation\ApiCallCheck;
use MageOS\WorkflowsWebapi\Test\Unit\Stub\IntegrationsStub;
use MageOS\WorkflowsWebapi\Test\Unit\Stub\WebapiConfigStub;
use PHPUnit\Framework\TestCase;

class ApiCallCheckTest extends TestCase
{
    private const READ = ['route' => 'GET /V1/orders', 'integration_id' => '1'];

    public function testACompleteStepIsFine(): void
    {
        $this->assertSame([], $this->check(self::READ));
        $this->assertSame([], $this->check(['integration_id' => '2', 'allow_full_access' => true] + self::READ));
    }

    public function testTheRouteCannotComeFromAVariable(): void
    {
        $this->assertSame([ApiCallCheck::CODE_ROUTE_UNKNOWN], $this->check(['route' => '{{ trigger.x }}'] + self::READ));
        $this->assertSame(
            [ApiCallCheck::CODE_ROUTE_UNKNOWN],
            $this->check(['route' => 'POST /V1/integration/admin/token'] + self::READ)
        );
    }

    public function testNobodyCallsWhatTheyMayNotDoThemselves(): void
    {
        $this->assertSame([ApiCallCheck::CODE_NOT_ALLOWED], $this->check(self::READ, allowed: false));
        $this->assertSame([], $this->check(self::READ, ValidationContext::MODE_SYSTEM, false));
    }

    public function testAWorkflowCannotSaveWorkflows(): void
    {
        $this->assertSame(
            [ApiCallCheck::CODE_ROUTE_UNKNOWN],
            $this->check(['route' => 'POST /V1/workflows'] + self::READ)
        );
    }

    public function testNobodyChangesTheDesignThroughAnIntegration(): void
    {
        $save = ['route' => 'PUT /V1/products/:sku'] + self::READ;
        $withoutDesign = ['Magento_Catalog::products'];
        $withDesign = [...$withoutDesign, 'Magento_Catalog::edit_product_design'];

        $this->assertSame([ApiCallCheck::CODE_NOT_ALLOWED], $this->check($save, allowed: $withoutDesign));
        $this->assertSame([], $this->check($save, allowed: $withDesign));
        // This integration may not do it either, and reading changes nothing
        $this->assertSame([], $this->check(['integration_id' => '3'] + $save, allowed: $withoutDesign));
        $this->assertSame([], $this->check(['route' => 'GET /V1/products/:sku'] + $save, allowed: $withoutDesign));
    }

    public function testConsentDoesNotGrantAttributePermissions(): void
    {
        $config = ['route' => 'GET /V1/products/:sku', 'integration_id' => '2', 'allow_full_access' => true];
        $allowed = ['Magento_Catalog::products'];
        $this->assertSame([ApiCallCheck::CODE_NOT_ALLOWED], $this->check($config, allowed: $allowed));
        $allowed[] = 'Magento_CatalogInventory::cataloginventory';
        $this->assertSame([], $this->check($config, allowed: $allowed));
    }

    public function testTheIntegrationMustBeActiveAndNotAllowedEverything(): void
    {
        foreach (['9', '2', '{{ trigger.x }}', '1{{ trigger.x }}', '1.0', '1e0', true, [1]] as $id) {
            $this->assertSame([ApiCallCheck::CODE_INTEGRATION], $this->check(['integration_id' => $id] + self::READ));
        }
    }

    /**
     * @param array<string, mixed> $config
     * @param string $mode
     * @param bool|string[] $allowed permissions of the author, or all or none
     * @return string[] error codes
     */
    private function check(
        array $config,
        string $mode = ValidationContext::MODE_ADMIN_CONTEXT,
        bool|array $allowed = true
    ): array {
        $authorization = new class ($allowed) implements AuthorizationInterface {
            public function __construct(private readonly bool|array $allowed)
            {
            }

            public function isAllowed($resource, $privilege = null)
            {
                return is_array($this->allowed) ? in_array($resource, $this->allowed, true) : $this->allowed;
            }
        };
        $check = new ApiCallCheck(
            new Routes(new WebapiConfigStub()),
            new IntegrationsStub(),
            $authorization
        );
        $definition = ['schema' => 4, 'entry' => 's1', 'steps' => [
            's1' => ['type' => 'action', 'action' => 'api.call', 'config' => $config, 'next' => null],
        ]];
        $subject = new ValidationSubject((string)json_encode($definition), null, 'manual', null, 'sales_order');
        return array_map(
            static fn (ValidationMessage $message) => $message->getCode(),
            $check->check($subject, new ValidationContext($mode))
        );
    }
}

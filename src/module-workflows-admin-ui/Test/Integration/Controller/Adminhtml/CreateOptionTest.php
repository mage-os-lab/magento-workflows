<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Test\Integration\Controller\Adminhtml;

use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Data\Form\FormKey;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\SalesRule\Api\RuleRepositoryInterface;
use Magento\TestFramework\TestCase\AbstractBackendController;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Model\Option\OptionSourcePool;
use MageOS\Workflows\Model\WorkflowExecution;
use MageOS\WorkflowsAdminUi\Model\Option\CreateForms;

/**
 * Somebody without a fitting cart price rule creates one while building a workflow
 *
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class CreateOptionTest extends AbstractBackendController
{
    /**
     * @var string
     */
    protected $uri = 'backend/mageos_workflows/data/createOption/source/coupon_rules';

    /**
     * @var string
     */
    protected $resource = 'MageOS_Workflows::manage';

    /**
     * @var string
     */
    protected $httpMethod = 'POST';

    public function testANewDiscountCreatesCodesRightAway(): void
    {
        $option = $this->post(['amount' => '15', 'kind' => 'by_percent']);

        $this->assertSame('15% off', $option['label']);
        $rule = $this->_objectManager->get(RuleRepositoryInterface::class)->getById((int) $option['value']);
        $this->assertSame(
            [true, 15.0, 1],
            [(bool) $rule->getIsActive(), (float) $rule->getDiscountAmount(), (int) $rule->getUsesPerCoupon()]
        );
        $this->assertContains(0, array_map('intval', $rule->getCustomerGroupIds()), 'Guests have to be able to use it');
        $this->assertContains(
            $option,
            $this->_objectManager->get(OptionSourcePool::class)->get('coupon_rules')->fetch('15%')
        );

        $result = $this->_objectManager->get(ActionPool::class)->get('marketing.generate_coupon')->execute(
            new ExecutionContext($this->_objectManager->create(WorkflowExecution::class), []),
            ['rule_id' => $option['value']]
        );
        $this->assertNotEmpty($result->getOutput()['coupon_code'], (string) $result->getError());
    }

    public function testADiscountCanHaveANameAndAnEnd(): void
    {
        $option = $this->post(['amount' => '15', 'kind' => 'by_percent', 'name' => ' Birthday ', 'days' => '30']);

        $this->assertSame('Birthday (15% off)', $option['label']);
        $rule = $this->_objectManager->get(RuleRepositoryInterface::class)->getById((int) $option['value']);
        $this->assertSame('Birthday', $rule->getName());
        $end = $this->_objectManager->get(TimezoneInterface::class)->date()->modify('+30 days')->format('Y-m-d');
        $this->assertSame($end, substr((string) $rule->getToDate(), 0, 10));
    }

    public function testAWrongEndIsExplained(): void
    {
        $answer = $this->post(['amount' => '15', 'kind' => 'by_percent', 'days' => 'soon']);
        $this->assertStringContainsString('whole number', $answer['error']);
    }

    public function testAWrongDiscountIsExplained(): void
    {
        $this->assertSame(['error' => 'A discount can be 100% at most.'], $this->post(['amount' => '150', 'kind' => 'by_percent']));
        $this->assertSame(400, $this->getResponse()->getHttpResponseCode());
    }

    public function testWhoeverMayNotCreateRulesIsNotOfferedTo(): void
    {
        $field = ['name' => 'rule_id', 'options_search' => ['source' => 'coupon_rules']];
        $forms = $this->_objectManager->create(CreateForms::class);
        $this->assertSame('Create a discount', $forms->addTo($field)['create']['label']);
        $this->assertStringContainsString('/createOption/source/coupon_rules/', $forms->addTo($field)['create']['endpoint']);
        $orders = ['name' => 'status', 'options_search' => ['source' => 'order_statuses']];
        $this->assertSame($orders, $forms->addTo($orders));

        $nobody = $this->createStub(AuthorizationInterface::class);
        $nobody->method('isAllowed')->willReturnCallback(
            static fn (string $resource): bool => $resource !== 'Magento_SalesRule::quote'
        );
        $forms = $this->_objectManager->create(CreateForms::class, ['authorization' => $nobody]);
        $this->assertSame($field, $forms->addTo($field));
        $this->assertNull($forms->getSource('coupon_rules'));
    }

    /**
     * @param array<string, string> $values
     * @return array<string, mixed>
     */
    private function post(array $values): array
    {
        $this->getRequest()->setMethod('POST')->setPostValue(
            $values + ['form_key' => $this->_objectManager->get(FormKey::class)->getFormKey()]
        );
        $this->dispatch($this->uri);

        return json_decode($this->getResponse()->getBody(), true);
    }
}

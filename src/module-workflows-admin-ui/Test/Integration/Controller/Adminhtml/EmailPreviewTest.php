<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Test\Integration\Controller\Adminhtml;

use Magento\Framework\Acl\Builder;
use Magento\Framework\Data\Form\FormKey;
use Magento\Sales\Model\Order;
use Magento\SalesRule\Model\Rule;
use Magento\TestFramework\Mail\Template\TransportBuilderMock;
use Magento\TestFramework\TestCase\AbstractBackendController;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * Looks at the email of a step with a real order and sends it to the admin.
 *
 * @magentoAppArea adminhtml
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 */
class EmailPreviewTest extends AbstractBackendController
{
    /**
     * @var string
     */
    protected $uri = 'backend/mageos_workflows/data/emailPreview';

    /**
     * @var string
     */
    protected $resource = 'MageOS_Workflows::dry_run';

    /**
     * @var string
     */
    protected $httpMethod = 'POST';

    /**
     * @magentoDataFixture Magento/Sales/_files/order.php
     */
    public function testShowsTheCompleteEmailAndSendsNothing(): void
    {
        $email = $this->post('emailPreview', 'mail');

        $this->assertSame('customer@example.com', $email['to']);
        $this->assertSame('Order 100000001 for $100.00', $email['subject']);
        $this->assertStringContainsString('Simple Product', $email['html']);
        $this->assertStringContainsString('</html>', $email['html'], 'The email comes in the design of the shop.');
        $this->assertSame([], $email['notes']);
        $this->assertSame($this->_auth->getUser()->getEmail(), $email['testTo']);
        $this->assertNull($this->_objectManager->get(TransportBuilderMock::class)->getSentMessage());
    }

    /**
     * @magentoDataFixture Magento/Sales/_files/order.php
     */
    public function testATestEmailOnlyGoesToTheSignedInAdmin(): void
    {
        $admin = $this->_auth->getUser()->getEmail();
        $this->assertSame(['ok' => true, 'to' => $admin], $this->post('emailTest', 'mail'));

        $sent = $this->_objectManager->get(TransportBuilderMock::class)->getSentMessage();
        $this->assertSame('Order 100000001 for $100.00', $sent->getSubject());
        $this->assertSame([$admin], array_map(static fn ($address) => $address->getEmail(), $sent->getTo()));
    }

    /**
     * @magentoDataFixture Magento/Sales/_files/order.php
     */
    public function testATestEmailCanGoToAnotherAddress(): void
    {
        $this->assertSame(
            ['ok' => true, 'to' => 'boss@example.com'],
            $this->post('emailTest', 'mail', ['to' => ' boss@example.com '])
        );
        $sent = $this->_objectManager->get(TransportBuilderMock::class)->getSentMessage();
        $this->assertSame(['boss@example.com'], array_map(static fn ($address) => $address->getEmail(), $sent->getTo()));
    }

    /**
     * @magentoDataFixture Magento/Sales/_files/order.php
     */
    #[TestWith(['MageOS_Workflows::manage'])]
    #[TestWith(['MageOS_Workflows::action_notify'])]
    public function testOnlyWhoMayAddAnEmailChoosesTheAddress(string $permission): void
    {
        $this->assertSame(
            ['error' => '"boss" is not an email address.'],
            $this->post('emailTest', 'mail', ['to' => 'boss'])
        );
        $this->_objectManager->get(Builder::class)->getAcl()
            ->deny($this->_auth->getUser()->getRoles(), $permission);
        $this->assertStringStartsWith(
            'You can only send a test to your own address',
            $this->post('emailTest', 'mail', ['to' => 'boss@example.com'])['error']
        );
        $this->assertNull($this->_objectManager->get(TransportBuilderMock::class)->getSentMessage());
        $this->assertTrue($this->post('emailTest', 'mail')['ok']);
    }

    /**
     * @magentoDataFixture Magento/Sales/_files/order.php
     */
    public function testACodeThatDoesNotExistYetLooksLikeOne(): void
    {
        $rule = $this->_objectManager->create(Rule::class);
        $rule->addData([
            'name' => 'Thanks', 'is_active' => 1, 'coupon_type' => Rule::COUPON_TYPE_SPECIFIC,
            'use_auto_generation' => 1, 'website_ids' => [1], 'customer_group_ids' => [0],
        ])->save();
        $email = $this->post('emailPreview', 'mail', ['definition' => (string) json_encode([
            'schema' => 5, 'entry' => 'code', 'steps' => [
                'code' => ['type' => 'action', 'action' => 'marketing.generate_coupon',
                    'config' => ['rule_id' => $rule->getId()], 'next' => 'mail'],
                'mail' => ['type' => 'action', 'action' => 'notify.email', 'config' => [
                    'to' => 'a@example.com', 'subject' => 'Thanks', 'body' => 'Code: {{ steps.code.coupon_code }}',
                ]],
            ],
        ])]);

        $this->assertStringContainsString('Code: SAVE-1234', $email['html']);
        $this->assertSame(['SAVE-1234 is only an example. Everybody gets a code of their own.'], $email['notes']);
    }

    public function testAStepWithoutAnEmailHasNoPreview(): void
    {
        $this->assertSame(['error' => 'This step has no email to show.'], $this->post('emailPreview', 'log'));
        $this->assertSame(400, $this->getResponse()->getHttpResponseCode());
    }

    /**
     * @param array<string, string> $more
     * @return array<string, mixed>
     */
    private function post(string $action, string $stepKey, array $more = []): array
    {
        $order = $this->_objectManager->create(Order::class)->loadByIncrementId('100000001');
        $this->getRequest()->setMethod('POST')->setPostValue($more + [
            'form_key' => $this->_objectManager->get(FormKey::class)->getFormKey(),
            'trigger_type' => 'event',
            'trigger_ref' => 'sales.order.created',
            'entity_type' => 'sales_order',
            'entity_id' => (string) $order->getId(),
            'step_key' => $stepKey,
            'definition' => json_encode(['schema' => 5, 'entry' => 'log', 'steps' => [
                'log' => ['type' => 'action', 'action' => 'flow.log', 'config' => ['message' => 'Hi'], 'next' => 'mail'],
                'mail' => ['type' => 'action', 'action' => 'notify.email', 'config' => [
                    'to' => '{{ trigger.customer_email }}',
                    'subject' => 'Order {{ trigger.increment_id }} for {{ trigger.grand_total }}',
                    'body' => "You bought:\n{{ trigger.items | lines }}",
                    'with_layout' => '1',
                ]],
            ]]),
        ]);
        $this->dispatch('backend/mageos_workflows/data/' . $action);

        return json_decode($this->getResponse()->getBody(), true);
    }
}

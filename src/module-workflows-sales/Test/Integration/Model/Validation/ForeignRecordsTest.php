<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSales\Test\Integration\Model\Validation;

use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Workflows\Api\Data\ValidationMessageInterface;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationSubject;
use MageOS\Workflows\Model\Validation\WorkflowValidator;
use MageOS\WorkflowsSales\Model\Rule\Condition\Order\Attribute;
use MageOS\WorkflowsSales\Model\Rule\Condition\Order\Combine;
use PHPUnit\Framework\TestCase;

/**
 * What a workflow of another shop brings along, checked with the real lists of this one
 *
 * @magentoAppArea adminhtml
 */
class ForeignRecordsTest extends TestCase
{
    public function testARuleThatDoesntExistStopsTheWorkflow(): void
    {
        $coupon = ['type' => 'action', 'action' => 'marketing.generate_coupon', 'config' => ['rule_id' => '99999']];

        $this->assertSame(['error CHOICE_MISSING a'], $this->check($coupon));
    }

    public function testAStatusOfAnotherShopIsNoticed(): void
    {
        $status = static fn (string $code): array
            => ['type' => 'action', 'action' => 'order.change_status', 'config' => ['status' => $code]];

        $this->assertSame([], $this->check($status('processing')));
        $this->assertSame(['warning CHOICE_MISSING a'], $this->check($status('packed_in_the_other_shop')));
    }

    public function testAnEmailTemplateOfMagentoIsKnown(): void
    {
        $email = static fn (string $template): array => ['type' => 'action', 'action' => 'notify.email', 'config' => [
            'to' => 'jane@example.com',
            'content' => 'template',
            'template_id' => $template,
        ]];

        $this->assertSame([], $this->check($email('sales_email_order_template')));
        $this->assertSame(['warning CHOICE_MISSING a'], $this->check($email('template_of_another_shop')));
        $this->assertSame(['error CHOICE_MISSING a'], $this->check($email('99999')));
    }

    public function testStoredKeysBelongInNamedCredentials(): void
    {
        $email = ['to' => 'jane@example.com', 'subject' => 'x', 'body' => '{{ secrets.erp }}'];
        $request = ['url' => 'https://example.com', 'auth_type' => 'bearer', 'auth_secret' => 'erp'];

        $this->assertSame(
            ['error TEXT_SECRET_NOT_ALLOWED a'],
            $this->check(['type' => 'action', 'action' => 'notify.email', 'config' => $email])
        );
        $this->assertSame([], $this->check(['type' => 'action', 'action' => 'notify.webhook', 'config' => $request]));
    }

    public function testACountryIsMeantByItsCode(): void
    {
        $hold = ['type' => 'action', 'action' => 'order.hold', 'config' => []];

        $this->assertSame([], $this->check($hold, 'DE'));
        $this->assertSame(['warning CONDITION_VALUE_UNKNOWN '], $this->check($hold, 'Germany'));
    }

    /**
     * @param array<string, mixed> $step
     * @return string[] severity, code and step
     */
    private function check(array $step, string $country = 'DE'): array
    {
        $conditions = ['type' => Combine::class, 'aggregator' => 'all', 'value' => '1', 'conditions' => [
            ['type' => Attribute::class, 'attribute' => 'shipping_country', 'operator' => '==', 'value' => $country],
        ]];
        $result = Bootstrap::getObjectManager()->get(WorkflowValidator::class)->validate(
            new ValidationSubject(
                (string) json_encode(['schema' => 5, 'entry' => 'a', 'steps' => ['a' => $step + ['next' => null]]]),
                (string) json_encode($conditions),
                'event',
                'sales.order.created',
                'sales_order',
                null,
                true
            ),
            new ValidationContext(ValidationContext::MODE_SYSTEM)
        );
        return array_values(array_map(
            static fn (ValidationMessageInterface $message): string => implode(' ', [
                $message->getSeverity(),
                $message->getCode(),
                (string) $message->getStepKey(),
            ]),
            $result->getMessages()
        ));
    }
}

<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsActionsCore\Test\Integration\Action\Customer;

use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Newsletter\Model\Subscriber;
use Magento\Newsletter\Model\SubscriberFactory;
use Magento\Newsletter\Model\SubscriptionManagerInterface;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\WorkflowsCustomer\Action\Customer\Anonymize;
use MageOS\WorkflowsCustomer\Model\CustomerNote;
use MageOS\WorkflowsActionsCore\Test\Integration\Action\ActionTestCase;

/**
 * customer.anonymize scrubs the documented field set on a real customer
 * (docs/07 note 4), requires confirm: true, and is idempotent (an
 * already-anonymized customer skips).
 *
 * @magentoAppIsolation enabled
 * @magentoDbIsolation enabled
 * @magentoAppArea adminhtml
 */
class AnonymizeTest extends ActionTestCase
{
    private CustomerRepositoryInterface $customerRepository;
    private Anonymize $action;

    protected function setUp(): void
    {
        $this->customerRepository = $this->resolve(CustomerRepositoryInterface::class);
        $this->action = $this->resolve(Anonymize::class);
    }

    /**
     * @magentoDataFixture Magento/Customer/_files/customer.php
     */
    public function testScrubsDocumentedFieldsWithConfirm(): void
    {
        $customerId = $this->customerId();
        $ctx = $this->buildContext($customerId, 1);

        $result = $this->action->execute($ctx, ['confirm' => true]);
        $this->assertTrue($result->isSuccess(), $result->getError() ?? '');
        $this->assertTrue((bool)$result->getOutput()['unsubscribed']);

        $scrubbed = $this->customerRepository->getById($customerId);
        $this->assertSame(
            sprintf('anonymized+%d@invalid.example', $customerId),
            strtolower((string)$scrubbed->getEmail())
        );
        $this->assertSame('Anonymized', $scrubbed->getFirstname());
        $this->assertSame('Customer', $scrubbed->getLastname());
        $this->assertNull($scrubbed->getDob());
        $this->assertNull($scrubbed->getTaxvat());
        // gender is an int-backed select attribute: clearing with '' persists
        // as 0 ("not specified"), which reads back '0', not null. Either way
        // no PII remains - assert emptiness, not null identity.
        $this->assertEmpty($scrubbed->getGender());
    }

    /**
     * @magentoDataFixture Magento/Customer/_files/customer.php
     */
    public function testRerunOnAnonymizedCustomerIsSkipped(): void
    {
        $customerId = $this->customerId();
        $ctx = $this->buildContext($customerId, 1);

        $this->assertTrue($this->action->execute($ctx, ['confirm' => true])->isSuccess());
        $second = $this->action->execute($ctx, ['confirm' => true]);
        $this->assertSame(ActionResultInterface::STATUS_SKIPPED, $second->getStatus());
    }

    /**
     * @magentoDataFixture Magento/Customer/_files/customer.php
     */
    public function testWithoutConfirmIsTerminalFailureAndDoesNotScrub(): void
    {
        $customerId = $this->customerId();
        $original = $this->customerRepository->getById($customerId)->getEmail();
        $ctx = $this->buildContext($customerId, 1);

        $result = $this->action->execute($ctx, []);
        $this->assertTrue($result->isFailure());
        $this->assertFalse($result->isRetryable());
        // Untouched.
        $this->assertSame($original, $this->customerRepository->getById($customerId)->getEmail());
    }

    /**
     * @magentoDataFixture Magento/Customer/_files/customer.php
     * @magentoDataFixture Magento/Customer/_files/customer_address.php
     */
    public function testRemovesAddressesNoteAndNewsletterEmail(): void
    {
        $customerId = $this->customerId();
        $note = $this->resolve(CustomerNote::class);
        $note->save($customerId, 'Called');
        $this->resolve(SubscriptionManagerInterface::class)->subscribeCustomer($customerId, 1);

        $result = $this->action->execute($this->buildContext($customerId, 1), ['confirm' => true]);

        $this->assertTrue($result->isSuccess(), $result->getError() ?? '');
        $this->assertSame([], $this->customerRepository->getById($customerId)->getAddresses());
        $this->assertSame('', $note->get($customerId));
        $subscriber = $this->resolve(SubscriberFactory::class)->create()->loadByCustomer($customerId, 1);
        $this->assertSame($result->getOutput()['email'], $subscriber->getSubscriberEmail());
        $this->assertSame(Subscriber::STATUS_UNSUBSCRIBED, (int)$subscriber->getSubscriberStatus());
    }

    private function customerId(): int
    {
        return (int)$this->customerRepository->get('customer@example.com')->getId();
    }
}

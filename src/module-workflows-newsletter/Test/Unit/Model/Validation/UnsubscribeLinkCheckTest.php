<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsNewsletter\Test\Unit\Model\Validation;

use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\Workflows\Model\Validation\ValidationSubject;
use MageOS\Workflows\Test\Unit\PackageLocator;
use MageOS\WorkflowsNewsletter\Model\Validation\UnsubscribeLinkCheck;
use PHPUnit\Framework\TestCase;

class UnsubscribeLinkCheckTest extends TestCase
{
    public function testAnEmailToManyCustomersGetsAHint(): void
    {
        $email = ['to' => '{{ trigger.email }}', 'subject' => 'Sale', 'body' => 'Buy now'];
        $this->assertSame(['send'], $this->check($email, 'schedule', 'customer'));
        $this->assertSame(['send'], $this->check(['to' => '{{ trigger.subscriber_email }}'] + $email, 'schedule', 'newsletter_subscriber'));
        $this->assertSame(['send'], $this->check($email, 'event', 'customer', 'product.wishlisted_customers'));
        $this->assertSame(['send'], $this->check(
            ['content' => 'html', 'body_html' => '<p>Buy now</p>', 'body' => 'unsubscribe_url'] + $email,
            'schedule',
            'customer'
        ));

        // With the link, to one customer, or to the team
        $link = 'Bye: {{ trigger.unsubscribe_url | link: "Unsubscribe" }}';
        $this->assertSame([], $this->check(['body' => $link] + $email, 'schedule', 'customer'));
        $this->assertSame([], $this->check(['subscribers_only' => '1'] + $email, 'schedule', 'customer'));
        $this->assertSame([], $this->check($email, 'event', 'customer'));
        $this->assertSame([], $this->check(['to' => 'team@example.com'] + $email, 'schedule', 'customer'));
        $this->assertSame([], $this->check(['to' => '{{ trigger.customer_email }}'] + $email, 'schedule', 'sales_order'));
        // Nobody knows what a template says
        $this->assertSame([], $this->check(['content' => 'template', 'template_id' => '3'] + $email, 'schedule', 'customer'));
    }

    public function testALoopOverCustomersIsOneToo(): void
    {
        $email = ['to' => '{{ item.email }}', 'subject' => 'Sale', 'body' => 'Buy now'];
        $this->assertSame(['send'], $this->checkLoop('data.find_customers', $email));
        $this->assertSame([], $this->checkLoop(
            'data.find_customers',
            ['body' => '{{ item.unsubscribe_url }}'] + $email
        ));
        $this->assertSame([], $this->checkLoop('data.find_orders', ['to' => '{{ item.customer_email }}'] + $email));
    }

    /**
     * Nobody wants to install a template and read first what is wrong with it
     */
    public function testNoTemplateOfTheGalleryNeedsTheHint(): void
    {
        $files = PackageLocator::globInPackages('templates/*.json');
        if ($files === []) {
            $this->markTestSkipped('The templates are in another package.');
        }
        foreach ($files as $file) {
            $workflow = json_decode((string) file_get_contents($file), true)['workflow'];
            $messages = (new UnsubscribeLinkCheck())->check(
                new ValidationSubject(
                    (string) json_encode($workflow['definition']),
                    null,
                    $workflow['trigger_type'],
                    $workflow['trigger_ref'],
                    $workflow['entity_type'],
                    isset($workflow['fan_out']) ? (string) json_encode($workflow['fan_out']) : null
                ),
                new ValidationContext()
            );
            $this->assertSame([], $messages, basename($file));
        }
    }

    /**
     * @param array<string, string> $email
     * @return string[] steps with the hint
     */
    private function check(array $email, string $triggerType, string $entityType, ?string $fanOut = null): array
    {
        return $this->getHints([
            'send' => ['type' => 'action', 'action' => 'notify.email', 'config' => $email, 'next' => null],
        ], 'send', $triggerType, $entityType, $fanOut);
    }

    /**
     * @param array<string, string> $email
     * @return string[]
     */
    private function checkLoop(string $action, array $email): array
    {
        return $this->getHints([
            'find' => ['type' => 'action', 'action' => $action, 'config' => [], 'next' => 'each'],
            'each' => ['type' => 'foreach', 'list' => 'steps.find.items', 'body' => 'send', 'next' => null],
            'send' => ['type' => 'action', 'action' => 'notify.email', 'config' => $email, 'next' => null],
        ], 'find', 'schedule', 'none', null);
    }

    /**
     * @param array<string, array<string, mixed>> $steps
     * @return string[]
     */
    private function getHints(array $steps, string $entry, string $triggerType, string $entityType, ?string $fanOut): array
    {
        $definition = (string) json_encode(['schema' => 5, 'entry' => $entry, 'steps' => $steps]);
        $messages = (new UnsubscribeLinkCheck())->check(
            new ValidationSubject($definition, null, $triggerType, '', $entityType, $fanOut),
            new ValidationContext()
        );
        foreach ($messages as $message) {
            $this->assertSame(ValidationMessage::SEVERITY_WARNING, $message->getSeverity());
        }
        return array_map(static fn (ValidationMessage $message): ?string => $message->getStepKey(), $messages);
    }
}

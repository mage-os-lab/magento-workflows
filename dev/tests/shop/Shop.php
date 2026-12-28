<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

use Magento\Customer\Api\AccountManagementInterface;
use Magento\Customer\Api\CustomerRepositoryInterface;
use Magento\Customer\Api\Data\CustomerInterface;
use Magento\Framework\App\Config\ConfigTypeInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Mail\MessageInterface;
use Magento\Framework\Mail\TransportInterface;
use Magento\Framework\MessageQueue\ConsumerFactory;
use Magento\Framework\ObjectManagerInterface;
use Magento\Sales\Model\Order;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\Template\TemplateInstaller;
use MageOS\Workflows\Model\Template\TemplateInstallRequest;
use MageOS\Workflows\Model\Validation\ValidationContext;

/** Something didn't happen as expected */
class Broken extends RuntimeException
{
}

/** Keeps every email instead of sending it */
class Mailbox implements TransportInterface
{
    /** @var array<int, array{to: string, subject: string, text: string}> */
    public static array $mails = [];

    public function __construct(private readonly MessageInterface $message)
    {
    }

    public function sendMessage()
    {
        $body = (string) preg_replace(
            '#^.*?\n\s*\n|<(style|head|title)\b.*?</\1>#si',
            '',
            quoted_printable_decode($this->message->getRawMessage())
        );
        if (getenv('KEEP')) {
            file_put_contents(getenv('KEEP') . '/' . count(self::$mails) . '-' . uniqid() . '.html', $body);
        }
        // One line per row of a table, and buttons with their address
        $body = (string) preg_replace(
            ['#</t[dh]>\s*(?=<t[dh])#', '#</tr>#', '#<a\b[^>]*href="([^"]*)"[^>]*>(?!http)([^<]+)</a>#s'],
            [' | ', "\n", '$2: $1'],
            $body
        );
        self::$mails[] = [
            'to' => implode(',', array_map(static fn ($to): string => $to->getEmail(), $this->message->getTo())),
            'subject' => (string) $this->message->getSubject(),
            'text' => trim((string) preg_replace("/\n\s*\n+/", "\n\n", html_entity_decode(strip_tags($body)))),
        ];
    }

    public function getMessage()
    {
        return $this->message;
    }
}

/** The settings of the shop, but emails are switched on: they end up in Mailbox, and serve.sh switches them off */
class Settings implements ConfigTypeInterface
{
    public function __construct(private readonly ConfigTypeInterface $settings)
    {
    }

    public function get($path = '')
    {
        return str_ends_with((string) $path, '/system/smtp/disable') ? '0' : $this->settings->get($path);
    }

    public function clean()
    {
        $this->settings->clean();
    }
}

/** Answers every HTTP request of a workflow with "200 OK" */
class Internet extends \GuzzleHttp\Client
{
    /** @var array<int, array{url: string, body: string, signed: bool}> */
    public static array $requests = [];

    public function request(string $method, $uri = '', array $options = []): \Psr\Http\Message\ResponseInterface
    {
        $headers = array_change_key_case((array) ($options['headers'] ?? []));
        self::$requests[] = [
            'url' => (string) $uri,
            'body' => (string) ($options['body'] ?? ''),
            'signed' => isset($headers['x-mageos-webhook-signature']),
        ];
        return new \GuzzleHttp\Psr7\Response(200, ['Content-Type' => 'application/json'], '{"ok": true}');
    }
}

/**
 * A real shop to try workflows in: creates orders, customers and products the
 * way Magento does, delivers the queue and moves the clock.
 */
class Shop
{
    /** consumer => its queue */
    private const CONSUMERS = [
        'event.trigger.consumer' => 'event.trigger',
        'mageos.workflow.execute' => 'mageos.workflow.execute',
        'mageos.workflow.resume' => 'mageos.workflow.resume',
    ];
    private const ADDRESS = [
        'firstname' => 'Jane', 'lastname' => 'Doe', 'street' => '1 Test Street', 'city' => 'Berlin',
        'postcode' => '10115', 'country_id' => 'DE', 'telephone' => '0301234',
    ];

    public readonly ObjectManagerInterface $om;
    private int $workflowId = 0;
    private int $lastNotice = 0;
    /** @var int[] */
    private array $others = [];
    private int $counter = 0;
    private int $rule = 0;

    /** The answers for questions without a default, by their type */
    public const TEAM = 'team@example.com';

    /**
     * @param array<string, string> $services classes that talk to a service outside the shop => their stand-ins
     */
    public function __construct(array $services = [])
    {
        $this->om = \Magento\Framework\App\Bootstrap::create(BP, $_SERVER)->getObjectManager();
        $this->om->get(\Magento\Framework\App\State::class)->setAreaCode('global');
        $doubles = [TransportInterface::class => Mailbox::class, \GuzzleHttp\Client::class => Internet::class];
        // After setup:di:compile the preferences are already resolved, only instance types still count
        $this->om->configure(['preferences' => $doubles, 'instanceTypes' => $doubles]);
        $shared = new ReflectionProperty(\Magento\Framework\ObjectManager\ObjectManager::class, '_sharedInstances');
        $shared->setValue(
            $this->om,
            // The package of a service may not be installed
            array_map(static fn (string $double): object => new $double(), array_filter($services, 'class_exists'))
                + $shared->getValue($this->om)
        );
        $types = new ReflectionProperty(\Magento\Framework\App\Config::class, 'types');
        $config = $this->om->get(\Magento\Framework\App\Config\ScopeConfigInterface::class);
        $all = $types->getValue($config);
        $types->setValue($config, ['system' => new Settings($all['system'])] + $all);
        $this->om->get(\Magento\Store\Model\StoreManagerInterface::class)->setCurrentStore('default');
        $this->om->get(\Magento\Framework\Registry::class)->register('isSecureArea', true);
    }

    // ---- workflows ---------------------------------------------------------

    /**
     * Installs a template the way the gallery does and switches it on
     *
     * @param array<int, array<string, mixed>> $questions
     * @param array<string, string> $answers
     */
    public function install(string $code, array $questions, array $answers): void
    {
        foreach ($questions as $question) {
            if (!isset($question['default'])) {
                $answers[$question['key']] ??= $this->answer((string) $question['type']);
            }
        }
        $result = $this->om->get(TemplateInstaller::class)->install(new TemplateInstallRequest(
            $code,
            $answers,
            WorkflowInterface::STATUS_DISABLED,
            ValidationContext::MODE_SYSTEM,
            'test'
        ));
        $this->workflowId = (int) $result->getWorkflow()->getWorkflowId();
        $problems = $result->getImportResult()->getValidationResult()->getMessages();
        $this->assert($problems === [], 'It has a problem: ' . ($problems ? $problems[0]->getMessage() : ''));
        $repository = $this->om->get(WorkflowRepositoryInterface::class);
        $repository->save($repository->getById($this->workflowId)->setStatus(WorkflowInterface::STATUS_ENABLED));
        $this->forgetMessages();
    }

    /**
     * Another workflow of the shop with one step, removed after the test
     *
     * @param array<string, mixed> $config
     */
    public function otherWorkflow(string $name, string $event, string $action, array $config): int
    {
        $repository = $this->om->get(WorkflowRepositoryInterface::class);
        $workflow = $this->om->create(WorkflowInterface::class);
        $workflow->setName($name)->setTriggerType(WorkflowInterface::TRIGGER_TYPE_EVENT)->setTriggerRef($event)
            ->setEntityType('sales_order')->setStatus(WorkflowInterface::STATUS_ENABLED)
            ->setDefinition((string) json_encode(['schema' => 5, 'entry' => 'step', 'steps' => [
                'step' => ['type' => 'action', 'action' => $action, 'config' => $config, 'next' => null],
            ]]));
        return $this->others[] = (int) $repository->save($workflow)->getWorkflowId();
    }

    public function remove(): void
    {
        $repository = $this->om->get(WorkflowRepositoryInterface::class);
        array_map($repository->deleteById(...), $this->others);
        $this->others = [];
        if ($this->workflowId > 0) {
            $repository->deleteById($this->workflowId);
            $this->workflowId = 0;
        }
    }

    private function answer(string $type): string
    {
        switch ($type) {
            case 'email':
                return self::TEAM;
            case 'url':
                return 'https://example.com/hook';
            case 'secret':
                $this->om->get(\MageOS\Workflows\Model\Variable\SecretsProviderInterface::class)->set('shop_test', 'key');
                return 'shop_test';
            case 'entity:coupon_rule':
                return (string) $this->cartPriceRule();
            default:
                throw new Broken('Say what to answer to a question of the type "' . $type . '".');
        }
    }

    /** Delivers what waits in the queue, like the consumers and the cron do */
    public function deliver(): void
    {
        // A message that was just sent can take a moment to appear
        for ($idle = 0; $idle < 2; $idle++) {
            foreach (self::CONSUMERS as $name => $queue) {
                $count = $this->countMessages($queue);
                if ($count > 0) {
                    $idle = -1;
                    $this->om->get(ConsumerFactory::class)->get($name)->process($count);
                }
            }
            usleep($idle < 0 ? 0 : 100000);
        }
        $this->forgetRecords();
    }

    /** Each process of a real shop starts without records in its memory */
    private function forgetRecords(): void
    {
        $this->om->get(\MageOS\Workflows\Model\Queue\EntityCacheCleaner::class)->clean();
    }

    private function countMessages(string $queue): int
    {
        if (!$this->om->get(\Magento\Framework\App\DeploymentConfig::class)->get('queue/amqp/host')) {
            return $this->number(
                'SELECT COUNT(*) FROM {queue_message_status} state JOIN {queue} queue ON queue.id = state.queue_id
                 WHERE queue.name = ? AND state.status IN (2, 5)',
                [$queue]
            );
        }
        $channel = $this->om->get(\Magento\Framework\Amqp\ConfigPool::class)->get('amqp')->getChannel();
        // A consumer that stops after some messages has often received one more. Give it back.
        $channel->basic_recover(true);
        return $channel->queue_declare($queue, true)[1];
    }

    /** The waiting time of all waiting runs is over */
    public function waitIsOver(): void
    {
        $this->sql(
            "UPDATE {mageos_workflow_execution_step} SET resume_at = '2020-01-01' WHERE status = 'waiting'
              AND execution_id IN (SELECT execution_id FROM {mageos_workflow_execution} WHERE workflow_id = ?)",
            [$this->workflowId]
        );
        $this->om->get(\MageOS\Workflows\Cron\ResumeSweeper::class)->execute();
        $this->deliver();
    }

    /** The time of the schedule has come */
    public function runSchedule(): void
    {
        $this->forgetRecords();
        $this->sql(
            "UPDATE {mageos_workflow_schedule_state} SET next_run_at = '2020-01-01' WHERE workflow_id = ?",
            [$this->workflowId]
        );
        $this->om->get(\MageOS\WorkflowsScheduler\Cron\RunScheduledWorkflows::class)->execute();
        $this->deliver();
    }

    /** Starts the workflow by hand for a record, like "Run workflow" above a list */
    public function start(int $recordId): void
    {
        $this->om->get(\MageOS\Workflows\Api\DispatcherInterface::class)
            ->dispatch($this->workflowId, ['entity_id' => $recordId], WorkflowInterface::TRIGGER_TYPE_MANUAL);
        $this->deliver();
    }

    /** Somebody answers the question about an order */
    public function decide(Order $order, bool $isApproved, string $note = ''): void
    {
        $uuid = (string) $this->value(
            "SELECT {mageos_workflow_approval}.uuid FROM {mageos_workflow_approval} JOIN {mageos_workflow_execution} run USING (execution_id)
             WHERE run.workflow_id = ? AND run.entity_id = ? AND {mageos_workflow_approval}.status = 'open'",
            [$this->workflowId, $order->getId()]
        );
        $this->assert($uuid !== '', 'Nobody was asked about order ' . $order->getIncrementId() . '. ' . $this->failure());
        $this->om->get(\MageOS\WorkflowsApprovals\Model\ApprovalService::class)
            ->decide($uuid, $isApproved ? 'approved' : 'rejected', $note === '' ? null : $note, [], 'admin', '1');
        $this->deliver();
    }

    /** Two days later, nobody has answered yet */
    public function remindOfDecisions(): void
    {
        $this->sql(
            "UPDATE {mageos_workflow_approval} SET remind_at = '2020-01-01' WHERE remind_at IS NOT NULL
              AND execution_id IN (SELECT execution_id FROM {mageos_workflow_execution} WHERE workflow_id = ?)",
            [$this->workflowId]
        );
        $this->om->get(\MageOS\WorkflowsApprovals\Cron\SendReminders::class)->execute();
    }

    /** What the runs of the workflow for a record ended with, such as "complete" */
    public function runs(int $recordId): string
    {
        return implode(',', $this->om->get(ResourceConnection::class)->getConnection()->fetchCol($this->prefixed(
            'SELECT status FROM {mageos_workflow_execution} WHERE workflow_id = ? AND entity_id = ? ORDER BY 1'
        ), [$this->workflowId, $recordId]));
    }

    public function failure(): string
    {
        return (string) $this->value(
            'SELECT step.error FROM {mageos_workflow_execution_step} step JOIN {mageos_workflow_execution} run
             USING (execution_id) WHERE run.workflow_id = ? AND step.error IS NOT NULL ORDER BY 1 DESC LIMIT 1',
            [$this->workflowId]
        );
    }

    // ---- what happened -----------------------------------------------------

    /** @phpstan-assert true $condition */
    public function assert(bool $condition, string $problem): void
    {
        if (!$condition) {
            throw new Broken($problem);
        }
    }

    public function forgetMessages(): void
    {
        Mailbox::$mails = [];
        Internet::$requests = [];
        $this->lastNotice = $this->number('SELECT COALESCE(MAX(notification_id), 0) FROM {adminnotification_inbox}');
    }

    /** Only notices created since this scenario started, without clearing the shop's inbox. */
    public function noticeCount(): int
    {
        return $this->number(
            'SELECT COUNT(*) FROM {adminnotification_inbox} WHERE notification_id > ?',
            [$this->lastNotice]
        );
    }

    /**
     * The one email that somebody got from the workflow. Order confirmations
     * and other emails of the shop itself don't count.
     *
     * @param string ...$parts texts it must contain
     */
    public function assertMail(string $to, string $subject, string ...$parts): void
    {
        $mails = $this->mailsTo($to, $subject);
        $all = implode(' | ', array_map(static fn (array $mail): string => $mail['to'] . ': ' . $mail['subject'], Mailbox::$mails));
        $this->assert(count($mails) === 1, sprintf('Expected one email "%s" to %s, got %d. Sent: %s', $subject, $to, count($mails), $all ?: 'nothing'));
        $text = $mails[0]['subject'] . "\n" . $mails[0]['text'];
        foreach ($parts as $part) {
            $this->assert(str_contains($text, $part), sprintf("The email doesn't contain \"%s\":\n%s", $part, $text));
        }
        $this->assert(preg_match('/\{\{|\{%|%param|\[object|Array/', $text) !== 1, "The email has an unread variable:\n" . $text);
        if (getenv('SHOW')) {
            echo "\n--- to $to: {$mails[0]['subject']}\n{$mails[0]['text']}\n---\n";
        }
    }

    public static function price(float|string $amount): string
    {
        return '$' . number_format((float) $amount, 2);
    }

    /** How an email writes a day */
    public static function day(string $time): string
    {
        return (new DateTimeImmutable($time))->format('M j, Y');
    }

    /** How an email writes the day of a time in UTC, which can be another one in the time zone of the shop */
    public function dayOf(string $time): string
    {
        $zone = $this->om->get(\Magento\Framework\Stdlib\DateTime\TimezoneInterface::class)->getConfigTimezone();

        return (new DateTimeImmutable($time, new DateTimeZone('UTC')))
            ->setTimezone(new DateTimeZone($zone))
            ->format('M j, Y');
    }

    public function assertNoMail(string $to, string $subject): void
    {
        $this->assert($this->mailsTo($to, $subject) === [], sprintf('Nobody expected the email "%s" to %s.', $subject, $to));
    }

    /** @return array<int, array{to: string, subject: string, text: string}> */
    private function mailsTo(string $to, string $subject): array
    {
        return array_values(array_filter(
            Mailbox::$mails,
            static fn (array $mail): bool => $mail['to'] === $to && str_contains($mail['subject'], $subject)
        ));
    }

    public function assertNotice(string $title, string ...$parts): void
    {
        $text = (string) $this->value(
            "SELECT CONCAT(title, '\n', COALESCE(description, '')) FROM {adminnotification_inbox}
              WHERE notification_id > ? AND title LIKE ?",
            [$this->lastNotice, '%' . $title . '%']
        );
        $this->assert($text !== '', sprintf('There is no message "%s" in the admin.', $title));
        foreach ($parts as $part) {
            $this->assert(str_contains($text, $part), sprintf('The message doesn\'t contain "%s": %s', $part, $text));
        }
        $this->assert(!preg_match('/\{\{|\{%/', $text), 'The message has an unread variable: ' . $text);
        if (getenv('SHOW')) {
            echo "\n--- admin: $text\n---\n";
        }
    }

    public function assertNoNotice(string $title): void
    {
        $this->assert(
            $this->number(
                'SELECT COUNT(*) FROM {adminnotification_inbox} WHERE notification_id > ? AND title LIKE ?',
                [$this->lastNotice, '%' . $title . '%']
            ) === 0,
            sprintf('Nobody expected the message "%s" in the admin.', $title)
        );
    }

    public function assertStatus(Order $order, string $status): void
    {
        $actual = $this->reload($order)->getStatus();
        $this->assert($actual === $status, sprintf('The order is %s, not %s. %s', $actual, $status, $this->failure()));
    }

    public function assertComment(Order $order, string $text): void
    {
        $comments = array_map(
            static fn ($comment): string => (string) $comment->getComment(),
            $this->reload($order)->getStatusHistories()
        );
        $this->assert(
            array_filter($comments, static fn (string $comment): bool => str_contains($comment, $text)) !== [],
            sprintf('The order has no comment "%s", only: %s', $text, implode(' | ', $comments))
        );
    }

    // ---- records -----------------------------------------------------------

    /** @param array<string, mixed> $data */
    public function product(array $data = []): \Magento\Catalog\Model\Product
    {
        $sku = 'wf-test-' . getmypid() . '-' . ++$this->counter;
        $qty = $data['qty'] ?? 100;
        unset($data['qty']);
        $product = $this->om->create(\Magento\Catalog\Model\Product::class);
        $product->setData($data + [
            'type_id' => 'simple', 'attribute_set_id' => 4, 'website_ids' => [1], 'sku' => $sku,
            'name' => 'Test Product ' . $sku, 'url_key' => $sku, 'price' => 50, 'status' => 1, 'visibility' => 4, 'weight' => 1,
            'description' => 'A product for the test.', 'image' => '/t/e/test.jpg', 'tax_class_id' => 0,
            'stock_data' => ['use_config_manage_stock' => 1, 'qty' => $qty, 'is_in_stock' => (int) ($qty > 0)],
        ]);
        $product->setStoreId(0);
        $this->saveProduct($product);
        return $this->loadProduct((int) $product->getId());
    }

    public function loadProduct(int $id): \Magento\Catalog\Model\Product
    {
        return $this->om->create(\Magento\Catalog\Model\Product::class)->setStoreId(0)->load($id);
    }

    public function saveProduct(\Magento\Catalog\Model\Product $product): void
    {
        $this->om->get(\Magento\Catalog\Model\ResourceModel\Product::class)->save($product);
        $this->index((int) $product->getId());
    }

    public function deleteProduct(\Magento\Catalog\Model\Product $product): void
    {
        $this->om->get(\Magento\Catalog\Model\ResourceModel\Product::class)->delete($product);
    }

    /** What the cron does for indexes that are updated on schedule */
    private function index(int $productId): void
    {
        $this->om->get(\Magento\CatalogInventory\Model\Indexer\Stock\Processor::class)->reindexRow($productId, true);
        $this->om->get(\Magento\Catalog\Model\Indexer\Product\Price\Processor::class)->reindexRow($productId, true);
    }

    public function setStock(\Magento\Catalog\Model\Product $product, float $qty): void
    {
        $registry = $this->om->create(\Magento\CatalogInventory\Api\StockRegistryInterface::class);
        $item = $registry->getStockItemBySku($product->getSku());
        $registry->updateStockItemBySku($product->getSku(), $item->setQty($qty)->setIsInStock($qty > 0));
        $this->index((int) $product->getId());
        $this->detectStockChanges();
    }

    /** Remembers the stock the first time, reports changes after that */
    public function detectStockChanges(): void
    {
        $this->om->get(\MageOS\WorkflowsInventory\Model\StockChangeDetector::class)->execute();
    }

    /** @param array<string, mixed> $data */
    public function customer(array $data = []): CustomerInterface
    {
        $customer = $this->om->create(\Magento\Customer\Api\Data\CustomerInterfaceFactory::class)->create();
        $customer->setWebsiteId(1)->setStoreId(1)->setFirstname('Jane')->setLastname('Doe')->setGroupId(1)
            ->setEmail(uniqid('jane-') . '@example.com');
        foreach ($data as $field => $value) {
            $customer->{'set' . str_replace('_', '', ucwords($field, '_'))}($value);
        }
        $groupId = $customer->getGroupId();
        $created = $this->om->get(AccountManagementInterface::class)->createAccount($customer, 'Test-1234567');
        // Magento 2.4.5 lets nobody choose the group of a new account
        return $this->om->get(CustomerRepositoryInterface::class)->save($created->setGroupId($groupId));
    }

    public function loadCustomer(int $id): CustomerInterface
    {
        $this->om->get(\Magento\Customer\Model\CustomerRegistry::class)->remove($id);
        return $this->om->create(CustomerRepositoryInterface::class)->getById($id);
    }

    /** With the email address or the ID of a customer, like the form in the footer does */
    public function subscribe(string|int $who): void
    {
        $manager = $this->om->get(\Magento\Newsletter\Model\SubscriptionManagerInterface::class);
        is_int($who) ? $manager->subscribeCustomer($who, 1) : $manager->subscribe($who, 1);
    }

    public function unsubscribe(int $customerId): void
    {
        $this->om->get(\Magento\Newsletter\Model\SubscriptionManagerInterface::class)
            ->unsubscribeCustomer($customerId, 1);
    }

    /**
     * Places an order paid by check. The default product costs $total before shipping.
     *
     * @param array<string, mixed> $options customer, email, shipping (address fields), coupon, product, qty
     */
    public function order(float $total = 50, array $options = []): Order
    {
        $product = $options['product'] ?? $this->product(['price' => $total]);
        $quote = $this->om->create(\Magento\Quote\Model\Quote::class);
        $quote->setStoreId(1)->setIsActive(true);
        $customer = $options['customer'] ?? null;
        $email = $customer ? $customer->getEmail() : ($options['email'] ?? uniqid('guest-') . '@example.com');
        if ($customer) {
            $quote->assignCustomer($customer);
        } else {
            $quote->setCustomerIsGuest(true)->setCheckoutMethod('guest')->setCustomerEmail($email);
        }
        $quote->addProduct($product, new \Magento\Framework\DataObject(['qty' => $options['qty'] ?? 1]));
        $quote->getBillingAddress()->addData(self::ADDRESS + ['email' => $email]);
        $quote->getShippingAddress()->addData(($options['shipping'] ?? []) + self::ADDRESS + ['email' => $email]);
        $quote->getShippingAddress()->setCollectShippingRates(true)->collectShippingRates()
            ->setShippingMethod('flatrate_flatrate');
        if (isset($options['coupon'])) {
            $quote->setCouponCode($options['coupon']);
        }
        $quote->getPayment()->setMethod('checkmo');
        $quote->collectTotals();
        $this->om->get(\Magento\Quote\Api\CartRepositoryInterface::class)->save($quote);
        $orderId = (int) $this->om->create(\Magento\Quote\Api\CartManagementInterface::class)->placeOrder($quote->getId());
        return $this->om->create(Order::class)->load($orderId);
    }

    /** @param array<string, mixed> $options customer, product */
    public function cart(float $total, array $options): \Magento\Quote\Model\Quote
    {
        $quote = $this->om->create(\Magento\Quote\Model\Quote::class)->setStoreId(1)->setIsActive(true);
        $quote->assignCustomer($options['customer']);
        $quote->addProduct($options['product'] ?? $this->product(['price' => $total]), 1);
        // Before Magento 2.4.7 only a saved cart knows its items
        $this->om->get(\Magento\Quote\Api\CartRepositoryInterface::class)->save($quote);
        $quote->setTotalsCollectedFlag(false)->collectTotals();
        $this->om->get(\Magento\Quote\Api\CartRepositoryInterface::class)->save($quote);
        $this->sql(
            'UPDATE {quote} SET updated_at = ? WHERE entity_id = ?',
            [$this->ago('5 hours'), $quote->getId()]
        );
        return $quote;
    }

    /**
     * Carts nobody touched for hours, or invoices nobody paid for days. The first run only notes the time,
     * so that a new workflow leaves old records alone.
     *
     * @param class-string $detector
     */
    public function detectOld(string $detector): void
    {
        $this->om->get($detector)->execute();
        $flags = $this->om->get(\Magento\Framework\FlagManager::class);
        $code = \MageOS\WorkflowsSales\Model\AgedRecords::getFlagCode($detector::EVENT_NAME);
        $flags->saveFlag($code, array_map(
            static fn (int $time): int => $time - 2 * 86400,
            (array) $flags->getFlagData($code)
        ));
        $this->om->get($detector)->execute();
        $this->deliver();
    }

    public function reload(Order $order): Order
    {
        return $this->om->create(Order::class)->load($order->getId());
    }

    /** @param bool $isPaid false for an invoice the customer still has to pay */
    public function invoice(Order $order, bool $isPaid = true): \Magento\Sales\Model\Order\Invoice
    {
        $order = $this->reload($order);
        // Magento marks invoices as paid, unless the payment method says that the money is still to come
        $order->getPayment()->setIsTransactionPending(!$isPaid);
        $invoice = $this->om->create(\Magento\Sales\Model\Service\InvoiceService::class)->prepareInvoice($order);
        $invoice->setRequestedCaptureCase($isPaid ? 'offline' : 'not_capture')->register();
        $order->setIsInProcess(true);
        $this->om->create(\Magento\Framework\DB\Transaction::class)->addObject($invoice)->addObject($order)->save();
        return $invoice;
    }

    public function ship(Order $order, ?int $quantity = null): int
    {
        $this->forgetRecords();
        $items = [];
        if ($quantity !== null) {
            $items[] = $this->om->create(\Magento\Sales\Api\Data\ShipmentItemCreationInterface::class)
                ->setOrderItemId($order->getAllVisibleItems()[0]->getItemId())
                ->setQty($quantity);
        }
        return (int) $this->om->create(\Magento\Sales\Api\ShipOrderInterface::class)->execute($order->getId(), $items);
    }

    public function addTracking(int $shipmentId, string $number, string $title): void
    {
        $shipment = $this->om->create(\Magento\Sales\Model\Order\Shipment::class)->load($shipmentId);
        $shipment->addTrack($this->om->create(\Magento\Sales\Model\Order\Shipment\Track::class)
            ->setNumber($number)->setCarrierCode('custom')->setTitle($title));
        $this->om->create(\Magento\Sales\Api\ShipmentRepositoryInterface::class)->save($shipment);
    }

    /** @param int|null $quantity of the first product, null for everything */
    public function refund(Order $order, ?int $quantity = null): void
    {
        $this->forgetRecords();
        $items = [];
        if ($quantity !== null) {
            $items[] = $this->om->create(\Magento\Sales\Api\Data\CreditmemoItemCreationInterface::class)
                ->setOrderItemId($order->getAllVisibleItems()[0]->getItemId())
                ->setQty($quantity);
        }
        $this->om->create(\Magento\Sales\Api\RefundOrderInterface::class)->execute($order->getId(), $items);
    }

    public function makeOlder(string $table, int $id, string $time, string $column = 'created_at'): void
    {
        $this->sql(sprintf('UPDATE {%s} SET %s = ? WHERE entity_id = ?', $table, $column), [$this->ago($time), $id]);
    }

    public function ago(string $time): string
    {
        return (new DateTimeImmutable('-' . $time, new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    }

    /** @param int $customerId 0 for a visitor without an account */
    public function review(\Magento\Catalog\Model\Product $product, int $stars, int $customerId, string $text): \Magento\Review\Model\Review
    {
        $review = $this->om->create(\Magento\Review\Model\Review::class);
        $review->setData(['nickname' => 'Jane', 'title' => 'My opinion', 'detail' => $text]);
        $review->setEntityId(1)->setEntityPkValue($product->getId())->setStatusId(2)->setCustomerId($customerId ?: null)
            ->setStoreId(1)->setStores([1])->save();
        $this->sql('INSERT IGNORE INTO {rating_store} (rating_id, store_id) SELECT rating_id, 1 FROM {rating}');
        foreach ($this->om->create(\Magento\Review\Model\ResourceModel\Rating\Collection::class) as $rating) {
            foreach ($this->om->create(\Magento\Review\Model\ResourceModel\Rating\Option\Collection::class)
                         ->addRatingFilter($rating->getId()) as $option) {
                if ((int) $option->getValue() === $stars) {
                    $this->om->create(\Magento\Review\Model\Rating::class)->setRatingId($rating->getId())
                        ->setReviewId($review->getId())->setCustomerId($customerId)->addOptionVote($option->getId(), $product->getId());
                }
            }
        }
        $review->aggregate();
        return $review;
    }

    public function cartPriceRule(array $data = []): int
    {
        if ($data === [] && $this->rule > 0) {
            return $this->rule;
        }
        $rule = $this->om->create(\Magento\SalesRule\Model\Rule::class);
        $rule->setData($data + [
            'name' => 'Workflow test', 'is_active' => 1, 'website_ids' => [1], 'customer_group_ids' => [0, 1, 2, 3],
            'coupon_type' => 2, 'use_auto_generation' => 1, 'simple_action' => 'by_percent', 'discount_amount' => 10,
        ])->save();
        if ($data === []) {
            $this->rule = (int) $rule->getId();
        }
        return (int) $rule->getId();
    }

    /** The code of the newest coupon of the rule the templates use */
    public function coupon(): string
    {
        return (string) $this->value(
            'SELECT code FROM {salesrule_coupon} WHERE rule_id = ? ORDER BY coupon_id DESC LIMIT 1',
            [$this->cartPriceRule()]
        );
    }

    /** A second run for the same record: the email has a new code again, and never none */
    public function assertNewCoupon(int $recordId, string $to, string $subject): void
    {
        $first = $this->coupon();
        $this->forgetMessages();
        $this->start($recordId);
        $this->waitIsOver();
        $this->assertMail($to, $subject, $this->coupon());
        $this->assert($this->coupon() !== $first, 'The second email has the code of the first one.');
    }

    public function couponCount(): int
    {
        return $this->number('SELECT COUNT(*) FROM {salesrule_coupon} WHERE rule_id = ?', [$this->cartPriceRule()]);
    }

    public function customerGroup(): int
    {
        $id = $this->number("SELECT customer_group_id FROM {customer_group} WHERE customer_group_code = 'Workflow VIP'");
        if ($id === 0) {
            $this->sql("INSERT INTO {customer_group} (customer_group_code, tax_class_id) VALUES ('Workflow VIP', 3)");
            return $this->customerGroup();
        }
        return $id;
    }

    /** @param array<string, mixed> $data */
    public function category(string $name, array $data = []): \Magento\Catalog\Model\Category
    {
        $category = $this->om->create(\Magento\Catalog\Model\Category::class);
        $category->setStoreId(0)->setData($data + [
            'name' => $name, 'is_active' => 1, 'include_in_menu' => 1, 'parent_id' => 2, 'path' => '1/2',
            'attribute_set_id' => $category->getDefaultAttributeSetId(), 'display_mode' => 'PRODUCTS',
            'url_key' => uniqid('wf-'),
        ])->save();
        return $category;
    }

    // ---- database ----------------------------------------------------------

    /** @param array<int, mixed> $bind */
    public function sql(string $sql, array $bind = []): void
    {
        $this->om->get(ResourceConnection::class)->getConnection()->query($this->prefixed($sql), $bind);
    }

    /** @param array<int, mixed> $bind */
    public function value(string $sql, array $bind = []): mixed
    {
        return $this->om->get(ResourceConnection::class)->getConnection()->fetchOne($this->prefixed($sql), $bind);
    }

    /** @param array<int, mixed> $bind */
    public function number(string $sql, array $bind = []): int
    {
        return (int) $this->value($sql, $bind);
    }

    /** {table} becomes the name with the prefix of the shop */
    private function prefixed(string $sql): string
    {
        $resource = $this->om->get(ResourceConnection::class);
        return (string) preg_replace_callback('/\{(\w+)\}/', static fn (array $m): string => $resource->getTableName($m[1]), $sql);
    }
}

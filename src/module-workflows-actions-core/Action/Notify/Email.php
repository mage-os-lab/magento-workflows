<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsActionsCore\Action\Notify;

use Magento\Framework\App\Area;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\MailException;
use Magento\Framework\Mail\Template\TransportBuilder;
use Magento\Framework\Mail\TransportInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\BatchCapableActionInterface;
use MageOS\Workflows\Api\ChecksConfigInterface;
use MageOS\Workflows\Api\ConfigFieldTypesInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\PreviewsEmailInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Api\SummarizesResultInterface;
use MageOS\Workflows\Model\Action\AbstractAction;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Model\Action\OnceGuard;
use MageOS\Workflows\Model\Email\TemplateRenderer;
use MageOS\Workflows\Model\Rule\AggregateProviderPool;
use MageOS\Workflows\Model\Rule\GuestAggregateProviderInterface;
use MageOS\Workflows\Model\Variable\EmailText;

/**
 * notify.email — sends a text, an HTML text or an email template. Every
 * recipient gets an email of their own and doesn't see the others.
 *
 * An email can't be taken back. OnceGuard remembers each one before it is sent,
 * so a step that the queue delivers twice doesn't send it again.
 */
class Email extends AbstractAction implements
    SimulateableActionInterface,
    BatchCapableActionInterface,
    ChecksConfigInterface,
    ConfigFieldTypesInterface,
    DescribesOutputInterface,
    PreviewsEmailInterface,
    SummarizesResultInterface
{
    private const TEXT = 'text';
    private const HTML_TEXT = 'html';
    private const TEMPLATE = 'template';

    private const PLAIN_TEMPLATE = 'mageos_workflows_adhoc';
    private const SHOP_TEMPLATE = 'mageos_workflows_adhoc_shop';

    private const MAX_RECIPIENTS = 100;
    /** Then the mail server is the problem, not an address */
    private const MAX_REFUSED = 3;

    public function __construct(
        private readonly TransportBuilder $transportBuilder,
        private readonly OnceGuard $onceGuard,
        private readonly StoreManagerInterface $storeManager,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly TemplateRenderer $templateRenderer,
        private readonly ?AggregateProviderPool $aggregates = null
    ) {
    }

    public function getCode(): string
    {
        return 'notify.email';
    }

    public function getLabel(): string
    {
        return (string)__('Send Email');
    }

    public function getDescription(): string
    {
        return (string)__('Sends an email to a customer, your team or anyone else.');
    }

    public function getGroup(): string
    {
        return (string)__('Notify');
    }

    public function getConfigForm(): array
    {
        return [
            [
                'name' => 'to',
                'label' => (string)__('To'),
                'type' => 'text',
                'format' => 'emails',
                'required' => true,
                'placeholder' => 'name@example.com',
                'help' => (string)__('Separate several addresses with commas. Everyone gets an email of their own.'),
            ],
            ...($this->newsletter() === null ? [] : [[
                'name' => 'subscribers_only',
                'label' => (string)__('Only send to newsletter subscribers'),
                'type' => 'boolean',
                'required' => false,
                'default' => false,
                'help' => (string)__(
                    'Adds an unsubscribe link. For email templates, add a link with {{var unsubscribe_url}}.'
                ),
            ]]),
            [
                'name' => 'content',
                'label' => (string)__('Content'),
                'type' => 'select',
                'required' => false,
                'default' => self::TEXT,
                // Steps from before this choice existed
                'default_if_set' => ['template_id' => self::TEMPLATE],
                'options' => [
                    ['value' => self::TEXT, 'label' => (string)__('Text')],
                    ['value' => self::HTML_TEXT, 'label' => (string)__('HTML')],
                    ['value' => self::TEMPLATE, 'label' => (string)__('Email template')],
                ],
            ],
            [
                'name' => 'subject',
                'label' => (string)__('Subject'),
                'type' => 'text',
                'required' => true,
                'depends' => ['content' => [self::TEXT, self::HTML_TEXT]],
            ],
            [
                'name' => 'body',
                'label' => (string)__('Text'),
                'type' => 'textarea',
                'required' => true,
                'depends' => ['content' => [self::TEXT]],
            ],
            [
                'name' => 'body_html',
                'label' => (string)__('HTML'),
                'type' => 'textarea',
                'required' => true,
                'placeholder' => '<p>Hello</p>',
                'depends' => ['content' => [self::HTML_TEXT]],
                'help' => (string)__('Values are always shown as text, without their HTML.'),
            ],
            [
                'name' => 'with_layout',
                'label' => (string)__('Add the header and footer of your shop'),
                'type' => 'boolean',
                'required' => false,
                'default' => true,
                // Steps from before this choice existed go out as they are
                'default_if_set' => ['body' => false, 'body_html' => false],
                'depends' => ['content' => [self::TEXT, self::HTML_TEXT]],
            ],
            [
                'name' => 'template_id',
                'label' => (string)__('Email template'),
                'type' => 'select',
                'required' => true,
                'options_search' => ['source' => 'email_templates', 'min_chars' => 0],
                'depends' => ['content' => [self::TEMPLATE]],
                'help' => (string)__(
                    'From Marketing > Email Templates. In the template, write {{var trigger.increment_id}} '
                    . 'to show the order number.'
                ),
            ],
            [
                'name' => 'sender',
                'label' => (string)__('From'),
                'type' => 'select',
                'required' => false,
                'default' => 'general',
                'options' => [
                    ['value' => 'general', 'label' => (string)__('General contact')],
                    ['value' => 'sales', 'label' => (string)__('Sales representative')],
                    ['value' => 'support', 'label' => (string)__('Customer support')],
                    ['value' => 'custom1', 'label' => (string)__('Custom email 1')],
                    ['value' => 'custom2', 'label' => (string)__('Custom email 2')],
                ],
                'help' => (string)__('Set the addresses under Stores > Configuration > Store Email Addresses.'),
            ],
            [
                'name' => 'reply_to',
                'label' => (string)__('Answers go to'),
                'type' => 'text',
                'format' => 'emails',
                'required' => false,
                'help' => (string)__('Leave empty for the address under "From".'),
            ],
        ];
    }

    /**
     * @inheritDoc
     */
    public function getConfigFieldTypes(): array
    {
        return ['subject' => self::MESSAGE, 'body' => self::EMAIL_TEXT, 'body_html' => self::HTML];
    }

    /**
     * @inheritDoc
     */
    public function findConfigProblems(array $config): array
    {
        return $this->boolConfig($config, 'subscribers_only') && $this->newsletter() === null
            ? ['subscribers_only' => (string)__('Install the newsletter workflow package to check subscriptions.')]
            : [];
    }

    /** Use the newsletter package's lookup by address without loading order history or requiring an account. */
    private function newsletter(): ?GuestAggregateProviderInterface
    {
        $provider = $this->aggregates?->getProviders('customer')['newsletter_status'] ?? null;
        return $provider instanceof GuestAggregateProviderInterface ? $provider : null;
    }

    public function getOutputFields(): array
    {
        return [
            'to' => (string)__('Recipients'),
            'subject' => (string)__('Subject'),
            'sent' => (string)__('Number of emails'),
        ];
    }

    /**
     * @inheritDoc
     */
    public function summarizeResult(array $output): string
    {
        return match (true) {
            empty($output['to']) => '',
            empty($output['subject']) => (string)__('Email to %1', $output['to']),
            default => (string)__('Email to %1: %2', $output['to'], $output['subject']),
        };
    }

    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        return $this->run($ctx, $config, false);
    }

    public function simulate(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        return $this->run($ctx, $config, true);
    }

    /**
     * @inheritDoc
     */
    public function previewEmail(ExecutionContextInterface $ctx, array $config): array
    {
        // A preview or test email must not let somebody unsubscribe a real customer.
        $link = $this->boolConfig($config, 'subscribers_only') ? '#' : null;
        [$template, $vars] = $this->getTemplate($ctx, $config, $this->getContent($config), $link);
        if ($template === null) {
            throw new LocalizedException(__('Choose an email template first.'));
        }
        return ['to' => implode(', ', $this->getRecipients((string)$this->stringConfig($config, 'to')))]
            + $this->templateRenderer->render($template, $vars, $this->getStoreId($ctx));
    }

    /**
     * @param array<string, mixed> $config
     */
    private function run(ExecutionContextInterface $ctx, array $config, bool $simulate): ActionResultInterface
    {
        $content = $this->getContent($config);
        $fields = [
            self::TEXT => ['to', 'subject', 'body'],
            self::HTML_TEXT => ['to', 'subject', 'body_html'],
            self::TEMPLATE => ['to', 'template_id'],
        ][$content] ?? ['content'];
        foreach ($fields as $field) {
            if ($this->stringConfig($config, $field) === null || $fields === ['content']) {
                return $this->missingConfig($field);
            }
        }
        $recipients = $this->getRecipients((string)$this->stringConfig($config, 'to'));
        $replyTo = $this->stringConfig($config, 'reply_to');
        foreach ($replyTo === null ? $recipients : [...$recipients, $replyTo] as $address) {
            if (!filter_var($address, FILTER_VALIDATE_EMAIL)) {
                return ActionResult::failure((string)__('"%1" is not an email address.', $address));
            }
        }
        if (count($recipients) > self::MAX_RECIPIENTS) {
            return ActionResult::failure(
                (string)__('An email can go to %1 addresses at most. Use a newsletter instead.', self::MAX_RECIPIENTS)
            );
        }
        $storeId = $this->getStoreId($ctx);
        $links = [];
        if ($this->boolConfig($config, 'subscribers_only')) {
            $newsletter = $this->newsletter();
            if ($newsletter === null) {
                return ActionResult::failure($this->findConfigProblems($config)['subscribers_only']);
            }
            $links = $this->subscriberLinks($newsletter, $recipients, $storeId);
            $recipients = array_keys($links);
            if ($recipients === []) {
                return ActionResult::skipped((string)__('No subscribed recipient has an unsubscribe link.'));
            }
        }
        if ($this->scopeConfig->isSetFlag('system/smtp/disable', ScopeInterface::SCOPE_STORE, $storeId)) {
            return ActionResult::failure((string)__(
                'Your shop doesn\'t send emails. Turn them on under Stores > Configuration > Advanced > System > '
                . 'Mail Sending Settings.'
            ));
        }

        $output = [
            'to' => implode(', ', $recipients),
            'subject' => $content === self::TEMPLATE ? '' : (string)$this->stringConfig($config, 'subject'),
            'sent' => count($recipients),
        ];
        if ($simulate) {
            return $this->simulated(
                $content === self::TEMPLATE
                    ? (string)__(
                        'Send the email template "%1" to %2',
                        $this->templateRenderer->getName((string)$config['template_id']),
                        $output['to']
                    )
                    : (string)__('Send the email "%1" to %2', $output['subject'], $output['to']),
                $output
            );
        }

        $sent = 0;
        $refused = [];
        foreach ($recipients as $recipient) {
            $mail = $this->stepKey($ctx) . ':' . $recipient;
            if (!$this->onceGuard->claim($ctx, $mail)) {
                continue;
            }
            try {
                $this->send($ctx, $config, $content, $recipient, $storeId, $links[$recipient] ?? null);
                $sent++;
            } catch (MailException $e) {
                // The mail server didn't take it: the next attempt may send this one again
                $this->onceGuard->release($ctx, $mail);
                $refused[$recipient] = $e->getMessage();
                if (count($refused) >= self::MAX_REFUSED) {
                    break;
                }
            } catch (\Exception $e) {
                $this->onceGuard->release($ctx, $mail);
                return ActionResult::failure((string)__('The email could not be created: %1', $e->getMessage()));
            }
        }
        if ($refused !== []) {
            return ActionResult::failure((string)__(
                'The email could not be sent to %1: %2',
                implode(', ', array_keys($refused)),
                reset($refused)
            ), true);
        }
        return $sent > 0
            ? ActionResult::success($output)
            : ActionResult::skipped((string)__('This email was already sent.'));
    }

    /**
     * The address on an order can differ from the account. Check it again on every retry.
     *
     * @param string[] $recipients
     * @return array<string, array{url: string, one_click: string|null}> unsubscribe links by subscribed address
     */
    private function subscriberLinks(
        GuestAggregateProviderInterface $newsletter,
        array $recipients,
        int $storeId
    ): array {
        $links = [];
        foreach ($recipients as $recipient) {
            $subscription = $newsletter->getGuestAggregates($recipient, $storeId);
            $url = $subscription['unsubscribe_url'] ?? null;
            if (($subscription['is_newsletter_subscribed'] ?? false) === true
                && is_string($url)
                && filter_var($url, FILTER_VALIDATE_URL)
                && in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)
            ) {
                $oneClick = $subscription['unsubscribe_one_click_url'] ?? null;
                $links[$recipient] = ['url' => $url, 'one_click' => is_string($oneClick) ? $oneClick : null];
            }
        }
        return $links;
    }

    /**
     * @param array<string, mixed> $config
     * @param array{url: string, one_click: string|null}|null $unsubscribe
     * @throws \Exception
     */
    private function send(
        ExecutionContextInterface $ctx,
        array $config,
        string $content,
        string $recipient,
        int $storeId,
        ?array $unsubscribe
    ): void {
        [$template, $vars] = $this->getTemplate($ctx, $config, $content, $unsubscribe['url'] ?? null);
        $this->transportBuilder
            ->setTemplateIdentifier($template)
            ->setTemplateOptions(['area' => Area::AREA_FRONTEND, 'store' => $storeId])
            ->setTemplateVars($vars)
            ->setFromByScope($this->stringConfig($config, 'sender', 'general'), $storeId)
            ->addTo($recipient);
        $replyTo = $this->stringConfig($config, 'reply_to');
        if ($replyTo !== null) {
            $this->transportBuilder->setReplyTo($replyTo);
        }
        $transport = $this->transportBuilder->getTransport();
        if ($unsubscribe !== null) {
            $this->addUnsubscribeHeaders($transport, $unsubscribe);
        }
        $transport->sendMessage();
    }

    /**
     * Mail apps show their own unsubscribe button for these (RFC 2369 and RFC 8058)
     *
     * @param array{url: string, one_click: string|null} $unsubscribe
     */
    private function addUnsubscribeHeaders(TransportInterface $transport, array $unsubscribe): void
    {
        $message = $transport->getMessage();
        // Before 2.4.8 Magento has no way to add a header. The link in the text works everywhere.
        if (!method_exists($message, 'getSymfonyMessage')) {
            return;
        }
        $headers = $message->getSymfonyMessage()->getHeaders();
        $headers->addTextHeader('List-Unsubscribe', '<' . ($unsubscribe['one_click'] ?? $unsubscribe['url']) . '>');
        if ($unsubscribe['one_click'] !== null) {
            $headers->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
        }
    }

    /**
     * @param array<string, mixed> $config
     * @return array{0: string|null, 1: array<string, mixed>} the email template and what it can show
     */
    private function getTemplate(
        ExecutionContextInterface $ctx,
        array $config,
        string $content,
        ?string $unsubscribeUrl
    ): array {
        $vars = [
            'trigger' => $ctx->getTrigger(),
            'steps' => $ctx->getSteps(),
            'workflow' => $ctx->getWorkflow(),
            'item' => $ctx->resolvePath('item'),
            'loop' => $ctx->resolvePath('loop'),
        ];
        if ($content === self::TEMPLATE) {
            if ($unsubscribeUrl !== null) {
                $vars['unsubscribe_url'] = $unsubscribeUrl;
            }
            return [$this->stringConfig($config, 'template_id'), $vars];
        }
        $body = $config[$content === self::HTML_TEXT ? 'body_html' : 'body'] ?? '';
        if ($unsubscribeUrl !== null) {
            $body .= sprintf(
                '<p><a href="%s">%s</a></p>',
                EmailText::escapeValue($unsubscribeUrl),
                EmailText::escapeValue((string) __('Unsubscribe'))
            );
        }
        return [
            $this->boolConfig($config, 'with_layout') ? self::SHOP_TEMPLATE : self::PLAIN_TEMPLATE,
            $vars + [
                'subject' => $this->stringConfig($config, 'subject'),
                // Both are safe HTML, see getConfigFieldTypes()
                'body' => $body,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $config
     */
    private function getContent(array $config): string
    {
        // Steps from before this choice existed have a template or a text
        return $this->stringConfig($config, 'content')
            ?? ($this->stringConfig($config, 'template_id') === null ? self::TEXT : self::TEMPLATE);
    }

    /**
     * @return string[]
     */
    private function getRecipients(string $list): array
    {
        $addresses = array_map('trim', preg_split('/[,;\s]+/', $list) ?: []);
        return array_values(array_unique(array_filter($addresses)));
    }

    /**
     * Changes made in the admin have no store view, but an email needs one for its design
     */
    private function getStoreId(ExecutionContextInterface $ctx): int
    {
        return $ctx->getStoreId() ?: (int)$this->storeManager->getDefaultStoreView()?->getId();
    }
}

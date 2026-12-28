<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Variable;

use MageOS\Workflows\Api\ActionInterface;
use MageOS\Workflows\Api\ConfigFieldTypesInterface;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Model\Lookup\RecordUrls;
use MageOS\Workflows\Model\Math\Expression;
use MageOS\Workflows\Model\Rule\ValueComparator;
use MageOS\Workflows\Model\Secrets\KeyAddress;
use MageOS\Workflows\Model\Secrets\RedactingSecretsProvider;
use MageOS\Workflows\Model\Secrets\SecretMask;
use MageOS\Workflows\Model\Text\Filters;
use MageOS\Workflows\Model\Text\Parser;
use MageOS\Workflows\Model\Text\Renderer;
use MageOS\Workflows\Model\Text\ShopFormat;
use MageOS\Workflows\Model\Text\ShopFormats;
use MageOS\Workflows\Model\Text\TextException;

/**
 * Fills the placeholders in a workflow's texts and settings.
 *
 * Deliberately NOT Magento\Framework\Filter\Template: no directive execution,
 * no method calls, dot-path array access only. Allowed roots: trigger, steps,
 * workflow, item, loop, secrets. Unknown paths resolve to empty string. Secrets
 * resolve via SecretsProviderInterface and are never echoed back into logs by
 * callers (redaction happens at the logging layer by value registration).
 *
 * The syntax is Liquid's (see Text\Parser and Text\Filters):
 *   {{ trigger.customer_email|lower }}
 *   {{ trigger.grand_total | times: 0.1 | round: 2 }}
 *   {{ trigger.items|pluck:'sku'|join:', ' }}
 *   {% if trigger.grand_total > 100 %} … {% else %} … {% endif %}
 *   {% for item in trigger.items %} … {% endfor %}
 */
class VariableResolver
{
    private const ALLOWED_ROOTS = ['trigger', 'steps', 'workflow', 'item', 'loop', 'secrets'];

    private readonly Parser $parser;
    /** @var array<int, Filters> by store */
    private array $filters = [];
    private readonly JsonText $json;

    public function __construct(
        private readonly SecretsProviderInterface $secretsProvider,
        private readonly ShopFormats $shopFormats,
        private readonly ReadableValue $readableValue,
        private readonly RecordUrls $recordUrls,
        private readonly ?SecretMask $secretMask = null
    ) {
        $this->parser = new Parser();
        $this->json = new JsonText();
    }

    /**
     * Fill in all placeholders of a text
     *
     * @throws TextException when its tags don't fit together or it gets out of hand
     */
    public function resolve(string $template, ExecutionContext $ctx): string
    {
        return $this->render($template, $ctx);
    }

    /**
     * The same for a text that people read: "$708.00" instead of 708.0000
     *
     * @throws TextException
     */
    public function resolveMessage(string $template, ExecutionContext $ctx): string
    {
        return $this->render($template, $ctx, null, false, true);
    }

    /**
     * @param (\Closure(string, bool): string)|null $write what a value becomes in the text, see Renderer
     * @param (\Closure(string): string)|null $writeText what the text around the values becomes
     */
    private function render(
        string $template,
        ExecutionContext $ctx,
        ?\Closure $write = null,
        bool $useHtml = false,
        bool $isForPeople = false,
        ?\Closure $writeText = null
    ): string {
        if (!str_contains($template, '{{') && !str_contains($template, '{%')) {
            return $writeText === null ? $template : $writeText($template);
        }
        $storeId = $ctx->getStoreId();
        $reader = $this->createReader($ctx);
        $renderer = new Renderer(
            fn (string $path): mixed => $this->resolvePath($path, $ctx),
            $this->filters[$storeId] ??= new Filters($this->getShopFormat($ctx)),
            new ValueComparator($this->getShopFormat($ctx)),
            $write,
            $useHtml,
            $isForPeople ? $reader : null,
            $writeText,
            $reader->getCurrencyOf(...),
            fn (string $algorithm, string $key, string $value): string
                => $this->sign($algorithm, $key, $value, $ctx->isSimulation())
        );
        return $renderer->render($this->parser->parse($template));
    }

    /**
     * Writes the values of a run as people know them
     */
    public function createReader(ExecutionContext $ctx): ValueReader
    {
        return new ValueReader(
            $this->readableValue,
            $this->getShopFormat($ctx),
            $ctx->resolvePath(...),
            (string) ($ctx->getWorkflow()['entity_type'] ?? '')
        );
    }

    private function getShopFormat(ExecutionContext $ctx): ShopFormat
    {
        return $this->shopFormats->get($ctx->getStoreId());
    }

    /**
     * The settings of an action with all placeholders filled in
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     * @throws TextException
     */
    public function resolveActionConfig(ActionInterface $action, array $config, ExecutionContext $ctx): array
    {
        if (KeyAddress::isOpen($action, $config)) {
            throw new TextException((string) __(
                'This step sends a stored key, so the server in its address can\'t come from a variable.'
            ));
        }
        $types = $action instanceof ConfigFieldTypesInterface ? $action->getConfigFieldTypes() : [];
        foreach ($config as $field => $value) {
            if (($types[$field] ?? null) === ConfigFieldTypesInterface::LITERAL) {
                continue;
            }
            $config[$field] = is_string($value) && isset($types[$field])
                ? $this->resolveTyped($value, $types[$field], $ctx)
                : $this->resolveConfig([$value], $ctx)[0];
        }
        return $config;
    }

    private function resolveTyped(string $value, string $type, ExecutionContext $ctx): string
    {
        switch ($type) {
            case ConfigFieldTypesInterface::CONDITIONS:
                return $this->resolveConditions($value, $ctx);
            case ConfigFieldTypesInterface::EXPRESSION:
                return $this->render(
                    Expression::unquotePlaceholders($value),
                    $ctx,
                    static fn (string $text): string => preg_match('/^-?\d+(\.\d+)?$/', $text)
                        ? '(' . $text . ')'
                        : '"' . addcslashes($text, '"\\') . '"'
                );
            case ConfigFieldTypesInterface::HTML:
                return $this->render($value, $ctx, EmailText::escapeValue(...), true, true);
            case ConfigFieldTypesInterface::EMAIL_TEXT:
                return EmailText::finish($this->render(
                    $value,
                    $ctx,
                    EmailText::escapeValue(...),
                    true,
                    true,
                    EmailText::escapeValue(...)
                ));
            case ConfigFieldTypesInterface::MESSAGE:
                return $this->resolveMessage($value, $ctx);
            case ConfigFieldTypesInterface::MARKUP:
                return $this->render(
                    $value,
                    $ctx,
                    static fn (string $text): string => strtr($text, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;']),
                    false,
                    true
                );
            case ConfigFieldTypesInterface::PROMPT:
                return $this->render(
                    $value,
                    $ctx,
                    static fn (string $text): string => PromptData::mark($text),
                    false,
                    true
                );
            case ConfigFieldTypesInterface::LINES:
            case ConfigFieldTypesInterface::JSON:
                if ($this->json->isJson($value)) {
                    return $this->json->finish($this->render($value, $ctx, $this->json->mark(...), true));
                }
                if ($type === ConfigFieldTypesInterface::JSON) {
                    return $this->render($value, $ctx, null, true);
                }
                return $this->render(
                    $value,
                    $ctx,
                    static fn (string $text): string => (string) preg_replace('/\R/', ' ', $text)
                );
            case ConfigFieldTypesInterface::OPTIONAL:
                $text = trim($this->resolve($value, $ctx));
                if ($text === '' && trim($value) !== '') {
                    throw new TextException(
                        (string) __('%1 has no value. Choose another one, or empty the field.', trim($value))
                    );
                }
                return $text;
            default:
                return $this->resolve($value, $ctx);
        }
    }

    private function resolveConditions(string $serialized, ExecutionContext $ctx): string
    {
        $tree = json_decode($serialized, true);
        if (!is_array($tree) || $tree === []) {
            return $serialized;
        }
        $resolve = function (array $node) use (&$resolve, $ctx): array {
            if (isset($node['value']) && !isset($node['conditions'])) {
                $node['value'] = is_array($node['value'])
                    ? $this->resolveConfig($node['value'], $ctx)
                    : $this->resolve((string) $node['value'], $ctx);
            }
            foreach ((array) ($node['conditions'] ?? []) as $index => $child) {
                $node['conditions'][$index] = is_array($child) ? $resolve($child) : $child;
            }
            return $node;
        };
        return (string) json_encode($resolve($tree), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Recursively interpolate all string values of a config array.
     * Keys are never interpolated: values, not structure.
     *
     * @param array<int|string, mixed> $config
     * @return array<int|string, mixed>
     * @throws TextException
     */
    public function resolveConfig(array $config, ExecutionContext $ctx): array
    {
        foreach ($config as $key => $value) {
            if (is_string($value)) {
                $config[$key] = $this->resolve($value, $ctx);
            } elseif (is_array($value)) {
                $config[$key] = $this->resolveConfig($value, $ctx);
            }
        }
        return $config;
    }

    /** Sign only with a named connection. Traces and simulations never create a live signature. */
    private function sign(string $algorithm, string $key, string $value, bool $simulated): string
    {
        $secret = $this->secretsProvider->get($key);
        if ($secret === null || $secret === '') {
            throw new TextException((string) __('The signing key is missing. Check the workflow connections.'));
        }
        if ($simulated || $this->secretsProvider instanceof RedactingSecretsProvider) {
            return '***signature***';
        }
        if ($this->secretMask === null) {
            throw new TextException((string) __('Signing is unavailable until workflow configuration is refreshed.'));
        }
        $digest = hash_hmac($algorithm, $value, $secret);
        $this->secretMask->rememberSignature($digest);
        return $digest;
    }

    /**
     * Resolve a single dot-path to its raw value (used by condition comparators)
     */
    public function resolvePath(string $path, ExecutionContext $ctx): mixed
    {
        $root = explode('.', $path, 2)[0];
        if (!in_array($root, self::ALLOWED_ROOTS, true)) {
            return null;
        }
        if ($root === 'secrets') {
            $key = substr($path, strlen('secrets.'));
            return $key === '' ? null : $this->secretsProvider->get($key);
        }
        if ($path === 'workflow.record_url') {
            return $this->recordUrls->getLink((string) ($ctx->getWorkflow()['entity_type'] ?? ''), $ctx->getEntityId());
        }
        return $ctx->resolvePath($path);
    }
}

<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Model\Import;

use Magento\Framework\UrlInterface;
use MageOS\Workflows\Api\ActionMetadataInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Option\OptionSourcePool;

/**
 * Finds what a workflow from a file brings from another shop. A discount or category that
 * doesn't exist here is taken out, so the step asks for one. Email and web addresses, and
 * numbers that mean something else here, are listed for the merchant to look at.
 */
class ShopCheck
{
    private const EMAIL = '/[\w.+-]+@[\w-]+(?:\.[\w-]+)+/u';
    private const WEB_ADDRESS = '#https?://[^\s"\'<>{}|]+#i';

    public function __construct(
        private readonly ActionPool $actionPool,
        private readonly OptionSourcePool $optionSourcePool,
        private readonly UrlInterface $url
    ) {
    }

    /**
     * @param array<string, mixed> $definition
     * @return array{definition: array<string, mixed>, points: string[]} what to look at, in sentences
     */
    public function check(array $definition): array
    {
        $points = [];
        foreach (is_array($definition['steps'] ?? null) ? $definition['steps'] : [] as $key => $step) {
            if (!is_array($step) || !is_array($step['config'] ?? null)) {
                continue;
            }
            $action = $this->getAction((string) ($step['action'] ?? ''));
            $title = $definition['ui']['nodes'][$key]['title'] ?? '';
            $title = is_string($title) && $title !== ''
                ? $title
                : $action?->getLabel()
                ?? (string) (($step['type'] ?? '') === 'approval' ? __('Ask for approval') : __('Unknown step'));

            foreach ($action?->getConfigForm() ?? [] as $field) {
                $name = (string) ($field['name'] ?? '');
                $value = $step['config'][$name] ?? null;
                if (!isset($field['options_search']) || !is_scalar($value)) {
                    continue;
                }
                [$definition['steps'][$key]['config'][$name], $point] = $this->checkChoice(
                    (string) $value,
                    $field,
                    $title
                );
                $points[] = $point;
            }
            array_push($points, ...$this->findAddresses($step['config'], $title));
        }
        return ['definition' => $definition, 'points' => array_values(array_unique(array_filter($points)))];
    }

    /**
     * @param array<string, mixed> $field
     * @return array{string, string|null} the value to keep and what to say
     */
    private function checkChoice(string $value, array $field, string $title): array
    {
        $source = (string) ($field['options_search']['source'] ?? '');
        if ($value === '' || str_contains($value, '{{') || !$this->optionSourcePool->has($source)) {
            return [$value, null];
        }
        $label = (string) ($field['label'] ?? $field['name']);
        if (isset($field['connection'])) {
            // The list may be incomplete, it comes from another service
            return [$value, (string) __('Step "%1": is "%2" right for this shop?', $title, $label)];
        }
        $options = array_column($this->optionSourcePool->get($source)->all(), 'label', 'value');
        if (array_keys($options) === ['']) {
            // Only a hint, such as "Connect Slack first"
            return [$value, null];
        }
        $isList = in_array($field['type'] ?? '', ['multiselect', 'tags'], true);
        $values = $isList ? array_map('trim', explode(',', $value)) : [$value];
        $known = array_filter($values, static fn (string $single): bool => isset($options[$single]));
        if ($known !== $values) {
            return [implode(',', $known), (string) __(
                'Choose "%1" in the step "%2": what the file has doesn\'t exist in this shop.',
                $label,
                $title
            )];
        }
        // The same number is something else in another shop, a code like "status" isn't
        $numbers = array_filter($known, 'ctype_digit');

        return [$value, $numbers === [] ? null : (string) __(
            'Step "%1": is %2 the right choice in this shop?',
            $title,
            implode(', ', array_map(static fn (string $number): string => (string) $options[$number], $numbers))
        )];
    }

    /**
     * @param array<string, mixed> $config
     * @return string[]
     */
    private function findAddresses(array $config, string $title): array
    {
        $texts = [];
        array_walk_recursive($config, static function (mixed $value) use (&$texts): void {
            $texts[] = is_string($value) ? $value : '';
        });
        $text = implode("\n", $texts);
        preg_match_all(self::WEB_ADDRESS, $text, $webAddresses);
        $text = (string) preg_replace(self::WEB_ADDRESS, '', $text);
        preg_match_all(self::EMAIL, $text, $emails);

        $ownHost = parse_url($this->url->getBaseUrl(), PHP_URL_HOST);
        $webAddresses = array_filter(
            array_map(static fn (string $url): string => rtrim($url, '.,;:!?)'), $webAddresses[0]),
            static fn (string $url): bool => parse_url($url, PHP_URL_HOST) !== $ownHost
        );
        return array_map(
            static fn (string $address): string => (string) __('Step "%1": is %2 right for this shop?', $title, $address),
            array_unique([...$emails[0], ...$webAddresses])
        );
    }

    private function getAction(string $code): ?ActionMetadataInterface
    {
        $action = $this->actionPool->has($code) ? $this->actionPool->get($code) : null;

        return $action instanceof ActionMetadataInterface ? $action : null;
    }
}

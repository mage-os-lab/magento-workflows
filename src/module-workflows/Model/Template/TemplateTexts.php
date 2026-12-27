<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Template;

use Magento\Framework\App\Area;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Locale\ResolverInterface;
use Magento\Store\Model\App\Emulation;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Workflows\Model\Definition\Definition;

/**
 * The texts inside the workflow of a template. Somebody who picks one gets the
 * names and what the team reads in the language of the admin, and what customers
 * read in the language of the shop.
 */
class TemplateTexts
{
    /** Settings of actions that people read. Everything else, like the question for an AI, has to stay as it is. */
    private const FIELDS = [
        'notify.email' => ['subject', 'body'],
        'notify.admin' => ['title', 'description'],
        'notify.slack' => ['message'],
        'order.add_comment' => ['comment'],
        'order.hold' => ['reason'],
        'order.cancel' => ['reason'],
        'order.send_payment_reminder' => ['message'],
        'return.change_status' => ['comment'],
        'gift_card.issue' => ['message'],
        'loyalty.change_points' => ['comment'],
    ];

    public function __construct(
        private readonly StoreManagerInterface $storeManager,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly ResolverInterface $localeResolver,
        private readonly Emulation $emulation
    ) {
    }

    /**
     * @param array<string, mixed> $workflow the "workflow" of a template
     * @return array<string, mixed>
     */
    public function translate(array $workflow): array
    {
        $forCustomers = [];
        self::map($workflow, static function (string $text, bool $isForCustomers) use (&$forCustomers): string {
            if ($isForCustomers) {
                $forCustomers[] = $text;
            }
            return $text;
        });
        $translated = $forCustomers === [] ? [] : $this->toLanguageOfShop(array_unique($forCustomers));

        return self::map(
            $workflow,
            static fn (string $text, bool $isForCustomers): string => $isForCustomers
                ? $translated[$text]
                : (string) __($text)
        );
    }

    /**
     * For the list of phrases
     *
     * @param array<string, mixed> $workflow
     * @return string[]
     */
    public static function collect(array $workflow): array
    {
        $texts = [];
        self::map($workflow, static function (string $text) use (&$texts): string {
            return $texts[] = $text;
        });
        return $texts;
    }

    /**
     * @param string[] $texts
     * @return array<string, string> text => translation
     */
    private function toLanguageOfShop(array $texts): array
    {
        $storeId = (int) $this->storeManager->getDefaultStoreView()?->getId();
        $locale = $this->scopeConfig->getValue('general/locale/code', ScopeInterface::SCOPE_STORE, $storeId);
        $translate = static fn (): array => array_combine(
            $texts,
            array_map(static fn (string $text): string => (string) __($text), $texts)
        );
        if ($storeId === 0 || $locale === $this->localeResolver->getLocale()) {
            return $translate();
        }
        $this->emulation->startEnvironmentEmulation($storeId, Area::AREA_FRONTEND, true);
        try {
            return $translate();
        } finally {
            $this->emulation->stopEnvironmentEmulation();
        }
    }

    /**
     * @param array<string, mixed> $workflow
     * @param callable(string, bool): string $translate gets a text and whether customers read it
     * @return array<string, mixed>
     */
    private static function map(array $workflow, callable $translate): array
    {
        $change = static function (array &$node, string $key, bool $isForCustomers = false) use ($translate): void {
            if (is_string($node[$key] ?? null) && trim($node[$key]) !== '') {
                $node[$key] = $translate($node[$key], $isForCustomers);
            }
        };
        $change($workflow, 'name');
        $change($workflow, 'description');
        foreach ($workflow['definition']['steps'] ?? [] as $stepKey => $step) {
            $config = (array) ($step['config'] ?? []);
            if (($step['type'] ?? '') === Definition::STEP_ACTION) {
                $code = (string) ($step['action'] ?? '');
                foreach (self::FIELDS[$code] ?? [] as $field) {
                    $change($config, $field, self::isForCustomers($code, $config));
                }
            }
            if (($step['type'] ?? '') === Definition::STEP_APPROVAL) {
                $change($config, 'title');
                $change($config, 'instructions');
                foreach (array_keys((array) ($config['payload_fields'] ?? [])) as $index) {
                    $change($config['payload_fields'][$index], 'label');
                }
            }
            if ($config !== []) {
                $step['config'] = $config;
            }
            foreach (array_keys((array) ($step['cases'] ?? [])) as $index) {
                $change($step['cases'][$index], 'label');
            }
            $workflow['definition']['steps'][$stepKey] = $step;
        }
        foreach (array_keys((array) ($workflow['definition']['ui']['nodes'] ?? [])) as $stepKey) {
            $change($workflow['definition']['ui']['nodes'][$stepKey], 'title');
        }
        return $workflow;
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function isForCustomers(string $action, array $config): bool
    {
        return match ($action) {
            // The address of a colleague is typed in, that of a customer comes from the record
            'notify.email' => str_contains((string) ($config['to'] ?? ''), '{{'),
            'order.add_comment' => !empty($config['is_visible_on_front']) || !empty($config['notify']),
            'return.change_status' => !empty($config['comment_visible']),
            'order.send_payment_reminder', 'gift_card.issue', 'loyalty.change_points' => true,
            default => false,
        };
    }
}

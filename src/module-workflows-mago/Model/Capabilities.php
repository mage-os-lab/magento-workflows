<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsMago\Model;

use Magento\Backend\Model\UrlInterface;
use Magento\Framework\AuthorizationInterface;
use MageOS\Workflows\Api\DescribesActionInterface;
use MageOS\Workflows\Api\NeedsSetupInterface;
use MageOS\Workflows\Api\TriggerMetadataProviderInterface;
use MageOS\Workflows\Model\Action\ActionPermissions;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Editor\SearchWords;
use MageOS\Workflows\Model\Lookup\RecordAccess;
use MageOS\Workflows\Model\Trigger\TriggerAvailability;

/**
 * Answer questions about this shop without loading forms, their options, or saved workflows.
 */
class Capabilities
{
    private const LIMIT = 8;

    public function __construct(
        private readonly TriggerMetadataProviderInterface $triggers,
        private readonly TriggerAvailability $availability,
        private readonly ActionPool $actions,
        private readonly SearchWords $words,
        private readonly RecordAccess $records,
        private readonly AuthorizationInterface $authorization,
        private readonly UrlInterface $url
    ) {
    }

    /**
     * @param string $query A topic or the name of a step
     * @param string|null $kind trigger, action or both when omitted
     * @return array<string, mixed>
     */
    public function search(string $query, ?string $kind): array
    {
        $terms = $this->terms($query);
        $words = $terms ? $this->words->getConfig()['searchWords'] : [];
        $matches = [];
        $counts = ['trigger' => 0, 'action' => 0];
        $groups = [];
        foreach ($this->choices($kind) as [$type, $code, $label, $group, $description]) {
            $title = mb_strtolower($label . ' ' . str_replace(['.', '_'], ' ', $code));
            $text = mb_strtolower($group . ' ' . $description . ' ' . ($words[$type . 's'][$code] ?? ''));
            $rank = 0;
            foreach ($terms as $forms) {
                if (self::hasAny($title, $forms)) {
                    $rank++;
                } elseif (!self::hasAny($text, $forms)) {
                    continue 2;
                }
            }
            // Give an unfiltered question examples from different parts of the shop.
            if (!$terms && !isset($groups[$type][$group])) {
                $rank++;
                $groups[$type][$group] = true;
            }
            $counts[$type]++;
            $matches[] = [$rank, $type, $code, $label, $description];
        }
        usort($matches, static fn (array $a, array $b): int => $b[0] <=> $a[0] ?: strcasecmp($a[3], $b[3]));
        $items = [];
        foreach (array_slice($matches, 0, self::LIMIT) as [, $type, $code, $label, $description]) {
            $item = [
                'kind' => $type,
                'capability' => mb_substr($label, 0, 120),
                'description' => mb_substr($description, 0, 320),
            ];
            $items[] = $type === 'action' ? $item + $this->setup($code) : $item;
        }
        return [
            'trigger_count' => $counts['trigger'],
            'action_count' => $counts['action'],
            'items' => $items,
            'more' => count($matches) > self::LIMIT,
        ];
    }

    /**
     * The assistant asks in English. Accept both "orders" and "order" for the same topic.
     *
     * @param string $query
     * @return array<int, string[]> what counts as each word
     */
    private function terms(string $query): array
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($query), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        return array_map(static fn (string $word): array => match (1) {
            // "category" isn't part of "categories", so look for both
            preg_match('/^[a-z]{2,}[^aeiou]y$/D', $word) => [$word, substr($word, 0, -1) . 'ies'],
            preg_match('/^[a-z]{2,}ies$/D', $word) => [$word, substr($word, 0, -3) . 'y'],
            preg_match('/^[a-z]{2,}(s|x|ch|sh)es$/D', $word) => [substr($word, 0, -2)],
            preg_match('/^[a-z]{3,}[^su]s$/D', $word) => [substr($word, 0, -1)],
            default => [$word],
        }, array_values(array_unique($words)));
    }

    /**
     * @param string[] $forms
     */
    private static function hasAny(string $text, array $forms): bool
    {
        foreach ($forms as $form) {
            if (str_contains($text, $form)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Use the same event sources and action permissions as the editor.
     *
     * @param string|null $kind
     * @return \Generator<int, array{string, string, string, string, string}>
     */
    private function choices(?string $kind): \Generator
    {
        if ($kind !== 'action') {
            if ($this->availability->runsSchedules()) {
                yield [
                    'trigger', 'schedule', (string) __('On a schedule'), '',
                    (string) __('Start at a chosen time or repeat regularly.'),
                ];
            }
            foreach ($this->triggers->getTriggers() as $trigger) {
                if ($trigger->isAvailable() && $this->records->isAllowed($trigger->getEntity())) {
                    yield [
                        'trigger', $trigger->getEvent(), $trigger->getLabel(),
                        (string) $trigger->getGroup(), (string) $trigger->getDescription(),
                    ];
                }
            }
        }
        if ($kind === 'trigger') {
            return;
        }
        foreach ($this->actions->getMetadata() as $code => $action) {
            if (!ActionPermissions::allows($action, $action->getAclResource(), $this->authorization->isAllowed(...))) {
                continue;
            }
            $entities = $action->getApplicableEntities();
            if ($entities && !array_filter($entities, $this->records->isAllowed(...))) {
                continue;
            }
            yield [
                'action', $code, $action->getLabel(), $action->getGroup(),
                $action instanceof DescribesActionInterface ? $action->getDescription() : '',
            ];
        }
    }

    /**
     * Check prerequisites only for the few actions actually shown. Never send connection details to chat.
     *
     * @param string $code
     * @return array<string, string>
     */
    private function setup(string $code): array
    {
        $action = $this->actions->get($code);
        if (!$action instanceof NeedsSetupInterface) {
            return [];
        }
        $missing = $action->getMissingSetup();
        if ($missing === null) {
            return ['setup' => 'saved_untested'];
        }
        if (!$this->authorization->isAllowed($missing['resource'])) {
            return ['setup' => 'ask_admin'];
        }
        // Use fixed instructions for known pages. A connector's own message can name a private account.
        $next = match ($missing['path']) {
            'mageos_workflows/connection/index' => __('Add a connection for this service, then test it.'),
            'adminhtml/system_config/edit/section/reports',
            'adminhtml/system_config/edit/section/reports/from_workflows/1' => __(
                'Under General Options, check Enable Reports, then Enable "Product View" Report. Both need to be Yes.'
            ),
            'adminhtml/system_config/edit/section/mageos_ai',
            'adminhtml/system_config/edit/section/mageos_ai/from_workflows/1' => __('Configure an AI provider.'),
            default => null,
        };
        if ($next === null) {
            return ['setup' => 'needs_setup'];
        }
        return [
            'setup' => 'needs_setup',
            'admin_url' => $this->url->getUrl($missing['path']),
            'next_step' => (string) $next,
        ];
    }
}

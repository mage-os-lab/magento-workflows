<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Template;

use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\Module\Manager as ModuleManager;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Trigger\TriggerRegistry;

/**
 * Whether a template works in this shop: with its triggers, actions, modules, edition
 * and schema, and with a title in a language the shop can show. The gallery says what
 * is missing.
 */
class CompatibilityChecker
{
    /**
     * Editions that satisfy each `requires.edition` value. 'any'/'community'
     * are always satisfied; the Commerce editions map to Magento's own
     * getEdition() strings, and 'b2b' additionally accepts the B2B module.
     */
    private const B2B_MODULE = 'Magento_B2b';

    public function __construct(
        private readonly ActionPool $actionPool,
        private readonly TriggerRegistry $triggerRegistry,
        private readonly ModuleManager $moduleManager,
        private readonly ProductMetadataInterface $productMetadata
    ) {
    }

    /**
     * @param string $locale the install locale the card will render in
     */
    public function check(TemplateSummary $summary, string $locale = LocalizedText::DEFAULT_LOCALE): CompatibilityResult
    {
        $reasons = [];
        $requires = $summary->getRequires();

        $schema = $requires['schema'] ?? null;
        if (is_int($schema) && $schema > Definition::SCHEMA_VERSION) {
            $reasons[] = new CompatibilityReason(
                CompatibilityReason::SCHEMA_TOO_NEW,
                __(
                    'Needs a newer version of the workflow extension. Update it to use this template.'
                )
            );
        }

        $missingModules = array_values(array_filter(
            $this->stringList($requires['modules'] ?? null),
            fn (string $module): bool => !$this->moduleManager->isEnabled($module)
        ));
        if ($missingModules !== []) {
            $reasons[] = new CompatibilityReason(
                CompatibilityReason::MISSING_MODULE,
                count($missingModules) === 1
                    ? __('Needs the extension %1, which isn\'t installed or is switched off.', $missingModules[0])
                    : __(
                        'Needs the extensions %1, which aren\'t installed or are switched off.',
                        implode(', ', $missingModules)
                    )
            );
        }

        // Triggers and steps of a missing extension are missing, too. Once is enough.
        $triggers = $missingModules === [] ? $this->stringList($requires['triggers'] ?? null) : [];
        $actions = $missingModules === [] ? $this->stringList($requires['actions'] ?? null) : [];
        foreach ($triggers as $trigger) {
            if ($this->triggerRegistry->getByEvent($trigger) === null) {
                $reasons[] = new CompatibilityReason(
                    CompatibilityReason::MISSING_TRIGGER,
                    __('Your shop doesn\'t have the start "%1" that this template needs.', $trigger)
                );
            }
        }

        foreach ($actions as $action) {
            if (!$this->actionPool->has($action)) {
                $reasons[] = new CompatibilityReason(
                    CompatibilityReason::MISSING_ACTION,
                    __('Your shop doesn\'t have the step "%1" that this template needs.', $action)
                );
            }
        }

        $editionReason = $this->checkEdition((string) ($requires['edition'] ?? 'any'));
        if ($editionReason !== null) {
            $reasons[] = $editionReason;
        }

        if (!LocalizedText::isResolvable($summary->getTitleData(), $locale)
            || !LocalizedText::isResolvable($summary->getDescriptionData(), $locale)) {
            $reasons[] = new CompatibilityReason(
                CompatibilityReason::MISSING_LOCALE,
                __(
                    'This template has no text for the language %1.',
                    $locale
                )
            );
        }

        return new CompatibilityResult($reasons);
    }

    private function checkEdition(string $edition): ?CompatibilityReason
    {
        $edition = $edition === '' ? 'any' : $edition;
        if ($edition === 'any' || $edition === 'community') {
            return null;
        }

        $installEdition = strtolower((string) $this->productMetadata->getEdition());
        $isCommerce = $installEdition !== '' && $installEdition !== 'community';

        if ($edition === 'enterprise') {
            return $isCommerce
                ? null
                : new CompatibilityReason(
                    CompatibilityReason::EDITION_MISMATCH,
                    __('Only works with Adobe Commerce.')
                );
        }

        if ($edition === 'b2b') {
            return ($isCommerce && $this->moduleManager->isEnabled(self::B2B_MODULE))
                ? null
                : new CompatibilityReason(
                    CompatibilityReason::EDITION_MISMATCH,
                    __('Only works with the B2B extension of Adobe Commerce.')
                );
        }

        // Unknown edition token: treat as unsatisfiable rather than silently ok.
        return new CompatibilityReason(
            CompatibilityReason::EDITION_MISMATCH,
            __('Only works with the edition "%1".', $edition)
        );
    }

    /**
     * @return string[]
     */
    private function stringList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        return array_values(array_filter(
            array_map(static fn ($v): string => is_string($v) ? $v : '', $value),
            static fn (string $v): bool => $v !== ''
        ));
    }
}

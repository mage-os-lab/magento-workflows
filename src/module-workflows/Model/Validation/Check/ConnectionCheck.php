<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Validation\Check;

use MageOS\Workflows\Model\Connection\Connection;
use MageOS\Workflows\Model\Connection\ConnectionStore;
use MageOS\Workflows\Model\Connection\ConnectionTypePool;
use MageOS\Workflows\Model\Connection\ConnectionUsage;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\Workflows\Model\Validation\ValidationSubject;

/**
 * A step that needs an account can't run once the account is gone.
 */
class ConnectionCheck implements CheckInterface
{
    public const CODE_CONNECTION_MISSING = 'CONNECTION_MISSING';

    public function __construct(
        private readonly ConnectionUsage $usage,
        private readonly ConnectionStore $connectionStore,
        private readonly ConnectionTypePool $types
    ) {
    }

    /**
     * @inheritDoc
     */
    public function check(ValidationSubject $subject, ValidationContext $context): array
    {
        if (!$subject->isEnabled()) {
            return [];
        }
        $messages = [];
        foreach ($subject->getDefinition()?->getSteps() ?? [] as $stepKey => $step) {
            foreach (($step['type'] ?? '') === Definition::STEP_ACTION
                ? $this->usage->getConnectionSettings($step)
                : [] as $setting
            ) {
                $name = ConnectionStore::nameIn($setting['value']);
                if ($this->connectionStore->get($name)?->type === $setting['type']) {
                    continue;
                }
                $messages[] = ValidationMessage::error(
                    self::CODE_CONNECTION_MISSING,
                    $setting['type'] === Connection::TYPE_KEY
                        ? (string) __('There is no password or key "%1". Choose another one or add it again.', $name)
                        : (string) __(
                            'The %1 account "%2" is not connected. Connect it again under Marketing > Automation > Connections.',
                            $this->types->get($setting['type'])?->getLabel() ?? $setting['type'],
                            $name
                        ),
                    (string) $stepKey,
                    field: $setting['field']
                );
            }
        }
        return $messages;
    }
}

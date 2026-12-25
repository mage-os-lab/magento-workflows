<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Secrets;

use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\AuthorizationException;
use MageOS\Workflows\Api\ActionMetadataInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Definition\StepNames;
use MageOS\Workflows\Model\Text\Parser;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationContextResolver;

/**
 * The stored passwords and keys a workflow uses. Adding one, or changing a step
 * that uses one, takes a permission of its own: the step decides where the key
 * is sent.
 */
class SecretReferences
{
    public const ACL = 'MageOS_Workflows::secrets';
    private const NAME = '/(?<![\w.])secrets\s*(?:\.|\[)\s*([a-z0-9_\-]+(?:\.[a-z0-9_\-]+)*)/i';
    private const START_FIELDS = ['trigger_type', 'trigger_ref', 'entity_type', 'conditions_serialized'];

    /** Where a step leads to is no part of what it does */
    private const EDGES = [
        'next', 'body', 'on_true', 'on_false', 'on_event', 'on_timeout', 'on_approved', 'on_rejected', 'default',
    ];

    public function __construct(
        private readonly ActionPool $actionPool,
        private readonly StepNames $stepNames,
        private readonly ValidationContextResolver $contextResolver,
        private readonly AuthorizationInterface $authorization
    ) {
    }

    /**
     * @param array<string, mixed> $fields the workflow as it should be saved, see WorkflowFields
     * @param array<string, mixed> ...$known what is stored: the live workflow and its draft
     * @throws AuthorizationException when this person may not make the change
     */
    public function assertMayChange(array $fields, array ...$known): void
    {
        if ($this->isAllowed()) {
            return;
        }
        $added = array_diff_key($this->findUses($fields), ...array_map($this->findUses(...), $known));
        if ($added === []) {
            return;
        }
        $step = reset($added);
        $permission = $this->getPermissionName();
        throw new AuthorizationException($step === ''
            ? __(
                'The start of this workflow uses a stored key. Only people with the permission "%1" can change it.',
                $permission
            )
            : __('Step "%1" uses a stored key. Only people with the permission "%2" can change it.', $step, $permission)
        );
    }

    /**
     * @throws AuthorizationException
     */
    public function assertMayStore(): void
    {
        if (!$this->isAllowed()) {
            throw new AuthorizationException(__(
                'Only people with the permission "%1" can store a password or key.',
                $this->getPermissionName()
            ));
        }
    }

    /**
     * The command line and cron have no person whose permissions count
     */
    private function isAllowed(): bool
    {
        return $this->contextResolver->resolve()->getAuthMode() !== ValidationContext::MODE_ADMIN_CONTEXT
            || $this->authorization->isAllowed(self::ACL);
    }

    private function getPermissionName(): string
    {
        return (string) __('Manage Connections, Passwords and Keys');
    }

    /**
     * Everything in a workflow that uses a stored key
     *
     * @param array<string, mixed> $fields
     * @return array<string, string> what it does => name of the step, '' for the start
     */
    private function findUses(array $fields): array
    {
        $uses = [];
        $start = array_intersect_key($fields, array_flip(self::START_FIELDS));
        if ($this->findInTexts($start) !== []) {
            $uses[$this->describe($start)] = '';
        }
        $definition = json_decode((string) ($fields['definition'] ?? ''), true);
        $steps = is_array($definition) ? $definition['steps'] ?? [] : [];
        foreach (is_array($steps) ? $steps : [] as $key => $step) {
            $step = is_array($step) ? array_diff_key($step, array_flip(self::EDGES)) : [];
            foreach (is_array($step['cases'] ?? null) ? $step['cases'] : [] as $index => $case) {
                unset($step['cases'][$index]['next']);
            }
            if ($this->findInTexts($step) !== [] || $this->findInFields($step) !== []) {
                $title = $definition['ui']['nodes'][$key]['title'] ?? '';
                $uses[$this->describe($step)] = $this->stepNames->getName($step, is_string($title) ? $title : '');
            }
        }
        return $uses;
    }

    /**
     * The same text for the same content, whatever order it is stored in
     */
    private function describe(mixed $value): string
    {
        if (!is_array($value)) {
            return is_bool($value) ? (string) (int) $value : (string) $value;
        }
        $parts = array_filter(array_map($this->describe(...), $value), static fn (string $part): bool => $part !== '');
        ksort($parts);

        return $parts === [] ? '' : (string) json_encode($parts);
    }

    /**
     * @return string[]
     */
    private function findInTexts(mixed $value): array
    {
        $names = [];
        foreach (is_array($value) ? $value : [] as $key => $item) {
            array_push($names, ...$this->findInTexts((string) $key), ...$this->findInTexts($item));
        }
        if (is_string($value)) {
            if (Parser::usesSecrets($value) && preg_match_all(self::NAME, $value, $matches)) {
                $names = $matches[1];
            }
            // Conditions are JSON inside the JSON, where "secrets" can be written in other ways
            if (in_array(ltrim($value)[0] ?? '', ['{', '['], true)) {
                array_push($names, ...$this->findInTexts(json_decode($value, true)));
            }
        }
        return $names;
    }

    /**
     * Fields that hold the name alone
     *
     * @param array<string, mixed> $step
     * @return string[]
     */
    private function findInFields(array $step): array
    {
        $config = is_array($step['config'] ?? null) ? $step['config'] : [];
        $names = [];
        foreach ($this->getAction($step)?->getConfigForm() ?? [] as $field) {
            $value = $config[$field['name'] ?? ''] ?? null;
            if (($field['type'] ?? '') === 'secret' && ($field['stores'] ?? '') === 'name'
                && is_string($value) && $value !== ''
            ) {
                $names[] = $value;
            }
        }
        return $names;
    }

    /**
     * @param array<string, mixed> $step
     */
    private function getAction(array $step): ?ActionMetadataInterface
    {
        $code = is_string($step['action'] ?? null) ? $step['action'] : '';
        $action = $this->actionPool->has($code) ? $this->actionPool->get($code) : null;

        return $action instanceof ActionMetadataInterface ? $action : null;
    }
}

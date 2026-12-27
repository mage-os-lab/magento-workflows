<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCode\Model;

use Magento\Framework\Authorization\RoleLocatorInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\LocalizedException;
use MageOS\Workflows\Model\ResourceModel\WorkflowDraft;
use MageOS\Workflows\Model\Template\ParameterEngine;
use MageOS\WorkflowsCode\Action\RunCode;

class ScriptAccess
{
    public const RESOURCE = 'MageOS_WorkflowsCode::run_code';

    public function __construct(
        private readonly RoleLocatorInterface $roles,
        private readonly AuthorizationInterface $authorization
    ) {
    }

    /**
     * A consumer has no admin session. A preview always needs the grant,
     * including previews that walk only to one step in the editor.
     */
    public function allowed(bool $interactive = false): bool
    {
        return (!$interactive && (string) $this->roles->getAclRoleId() === '')
            || $this->authorization->isAllowed(self::RESOURCE);
    }

    /**
     * Template parameters may configure other steps, but never turn a form
     * submission into source or a change to the selected data.
     *
     * @param array<string, mixed> $result
     * @param array<string, mixed> $workflow
     * @return array<string, mixed>
     * @throws LocalizedException
     */
    public function afterApply(ParameterEngine $subject, array $result, array $workflow): array
    {
        foreach ((array) ($result['definition']['steps'] ?? []) as $key => $step) {
            if (($step['type'] ?? '') !== 'action' || ($step['action'] ?? '') !== RunCode::CODE) {
                continue;
            }
            $original = $workflow['definition']['steps'][$key] ?? [];
            if (($original['type'] ?? '') !== 'action' || ($original['action'] ?? '') !== RunCode::CODE
                || ($original['config'] ?? []) !== ($step['config'] ?? [])
            ) {
                throw new LocalizedException(__('Template parameters cannot change Run Code settings.'));
            }
        }
        return $result;
    }

    /**
     * Incomplete drafts are stored before the normal publication checks.
     *
     * @param array<string, mixed> $settings
     * @throws AuthorizationException
     */
    public function beforeSave(
        WorkflowDraft $subject,
        int $workflowId,
        array $settings
    ): void {
        $json = (string) ($settings['definition'] ?? '');
        if ($json === '') {
            return;
        }
        $definition = json_decode($json, true);
        foreach ((array) ($definition['steps'] ?? []) as $step) {
            if (($step['type'] ?? '') === 'action' && ($step['action'] ?? '') === RunCode::CODE && !$this->allowed()) {
                throw new AuthorizationException(__('You need permission to add or edit a Run Code step.'));
            }
        }
    }
}

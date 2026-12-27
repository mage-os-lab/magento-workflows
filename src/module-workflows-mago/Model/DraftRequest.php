<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsMago\Model;

use Magento\Backend\Model\UrlInterface;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Encryption\EncryptorInterface;
use MageOS\WorkflowsAdminUi\Model\EditorUrl;
use MageOS\WorkflowsAi\Model\Provider;

/**
 * An editable instruction, never a workflow or a call to another model.
 *
 * Mago releases the session lock before it calls a tool. Keep the text out of URLs, logs and other
 * administrators' sessions. Opening a link is safe to repeat and never submits the instruction.
 */
class DraftRequest
{
    public const MAX_LENGTH = 2000;
    private const MINUTES = 30;

    /**
     * @param CacheInterface $cache
     * @param EncryptorInterface $encryptor
     * @param EditorUrl $editor
     * @param UrlInterface $url
     * @param ResourceConnection $resource
     * @param Provider $provider
     */
    public function __construct(
        private readonly CacheInterface $cache,
        private readonly EncryptorInterface $encryptor,
        private readonly EditorUrl $editor,
        private readonly UrlInterface $url,
        private readonly ResourceConnection $resource,
        private readonly Provider $provider
    ) {
    }

    /**
     * Make a temporary editor link for a request from the signed-in administrator.
     *
     * @param string $text
     * @param int|null $workflowId
     * @param int $userId
     * @return array<string, mixed>
     */
    public function prepare(string $text, ?int $workflowId, int $userId): array
    {
        if ($userId <= 0 || $text === '' || mb_strlen($text) > self::MAX_LENGTH) {
            return ['error' => 'Describe one automation in at most 2000 characters.'];
        }
        if (!$this->editor->hasVisualEditor() || !$this->provider->isAvailable()) {
            return [
                'next_step' => 'Drafting needs the visual editor and an AI service. Offer a template instead.',
                'admin_url' => $this->url->getUrl('mageos_workflows/template/index'),
            ];
        }
        $params = [];
        if ($workflowId !== null) {
            $db = $this->resource->getConnection();
            if (!$db->fetchOne($db->select()
                ->from($this->resource->getTableName('mageos_workflow'), ['workflow_id'])
                ->where('workflow_id = ?', $workflowId))) {
                return ['error' => 'That workflow could not be found.'];
            }
            $params['workflow_id'] = $workflowId;
        }
        $token = bin2hex(random_bytes(16));
        if (!$this->cache->save(
            $this->encryptor->encrypt($text),
            $this->key($token, $userId, $workflowId),
            [],
            self::MINUTES * 60
        )) {
            return ['error' => 'The editor could not receive your request. Please try again.'];
        }
        return [
            'admin_url' => $this->url->getUrl(
                'mageos_workflows_canvas/canvas/edit',
                $params + ['suggestion' => $token]
            ),
            'new_workflow' => $workflowId === null,
            'expires_in_minutes' => self::MINUTES,
            'next_step' => $workflowId === null
                ? 'Review the request in the editor. Choose Build a draft there to create a disabled workflow to test.'
                : 'Review the request in the editor. Compare the proposal before you decide whether to use it.',
        ];
    }

    /**
     * Resolve a suggestion only in its original context.
     *
     * @param string $token
     * @param int $userId
     * @param int|null $workflowId
     * @return string
     */
    public function read(string $token, int $userId, ?int $workflowId): string
    {
        if ($userId <= 0 || preg_match('/^[a-f0-9]{32}$/D', $token) !== 1) {
            return '';
        }
        $encrypted = $this->cache->load($this->key($token, $userId, $workflowId));
        return $encrypted ? $this->encryptor->decrypt($encrypted) : '';
    }

    /**
     * Partition suggestions by administrator and target, including the blank editor.
     *
     * @param string $token
     * @param int $userId
     * @param int|null $workflowId
     * @return string
     */
    private function key(string $token, int $userId, ?int $workflowId): string
    {
        return 'WORKFLOWS_MAGO_' . $userId . '_' . ($workflowId ?? 0) . '_' . $token;
    }
}

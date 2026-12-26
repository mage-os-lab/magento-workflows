<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Model\Import;

use Magento\Backend\Model\Session;
use Magento\Framework\App\RequestInterface;
use MageOS\Workflows\Api\EditorConfigProviderInterface;

/**
 * Takes what the merchant should look at after an import along to the editor or form, which opens next
 */
class ImportedPoints implements EditorConfigProviderInterface
{
    private const KEY = 'mageos_workflows_imported';

    public function __construct(
        private readonly Session $session,
        private readonly RequestInterface $request
    ) {
    }

    /**
     * @param string[] $points
     */
    public function remember(int $workflowId, array $points): void
    {
        $this->session->setData(self::KEY, [$workflowId => $points]);
    }

    /**
     * @return string[] only the first time, then they are forgotten
     */
    public function take(int $workflowId): array
    {
        $points = $this->session->getData(self::KEY)[$workflowId] ?? [];
        if ($points !== []) {
            $this->session->unsetData(self::KEY);
        }
        return $points;
    }

    /**
     * @inheritDoc
     */
    public function getConfig(): array
    {
        return array_filter(['todo' => $this->take((int) $this->request->getParam('workflow_id'))]);
    }
}

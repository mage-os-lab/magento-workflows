<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Model\Editor;

use Magento\Backend\Model\UrlInterface;
use Magento\Framework\AuthorizationInterface;
use MageOS\Workflows\Api\EditorConfigProviderInterface;
use MageOS\Workflows\Model\Lookup\EntityLookupPool;
use MageOS\Workflows\Model\Lookup\TriggerRecordsPool;
use MageOS\Workflows\Model\Trigger\TriggerAvailability;
use MageOS\Workflows\Model\Trigger\TriggerRegistry;

/**
 * Do not offer a listener without its provider, or for a record the
 * administrator cannot look up. No listeners are started by this config.
 */
class RecordingConfig implements EditorConfigProviderInterface
{
    public function __construct(
        private readonly UrlInterface $url,
        private readonly AuthorizationInterface $acl,
        private readonly TriggerAvailability $availability,
        private readonly TriggerRegistry $triggers,
        private readonly EntityLookupPool $lookup,
        private readonly TriggerRecordsPool $records
    ) {
    }

    public function allowed(): bool
    {
        return $this->acl->isAllowed('MageOS_Workflows::view')
            && $this->acl->isAllowed('MageOS_Workflows::manage')
            && $this->acl->isAllowed('MageOS_Workflows::dry_run');
    }

    public function supports(string $entity, string $event): bool
    {
        return $this->lookup->has($entity) && $this->records->mayReadEvent($event)
            && $this->availability->getRecorder()?->supports($entity, $event);
    }

    public function getConfig(): array
    {
        if (!$this->allowed() || $this->availability->getRecorder() === null) {
            return [];
        }
        $events = [];
        foreach ($this->triggers->getAll() as $name => $trigger) {
            if ($this->supports((string) $trigger['entity'], $name)) {
                $events[] = $name;
            }
        }
        return $events === [] ? [] : [
            'endpoints' => ['recordEvent' => $this->url->getUrl('mageos_workflows/data/recordEvent')],
            'grants' => ['recordEvents' => $events],
        ];
    }
}

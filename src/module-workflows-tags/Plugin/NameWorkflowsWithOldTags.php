<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTags\Plugin;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Message\ManagerInterface;
use MageOS\Tags\Model\ResourceModel\Tag;
use MageOS\Tags\Model\TagCatalog;
use MageOS\Tags\Model\TagNames;
use MageOS\WorkflowsTags\Model\WorkflowTags;

/**
 * A workflow names its tags in a text. After "VIP" got another name, a workflow would wait for
 * it forever or create it again, so tell the merchant which ones to change. Merging deletes
 * the old tags and ends up here too.
 */
class NameWorkflowsWithOldTags
{
    private const MAX_NAMES = 10;

    public function __construct(
        private readonly Tag $tag,
        private readonly TagNames $tagNames,
        private readonly WorkflowTags $workflowTags,
        private readonly ResourceConnection $resourceConnection,
        private readonly AuthorizationInterface $authorization,
        private readonly ManagerInterface $messageManager
    ) {
    }

    public function aroundRename(TagCatalog $subject, callable $proceed, int $tagId, string $name): string
    {
        $old = $this->tag->getNames([$tagId]);
        $newName = $proceed($tagId, $name);
        // "vip" and "VIP" are the same tag
        if ($old !== [] && $this->tagNames->getKey($old[$tagId]) !== $this->tagNames->getKey($newName)) {
            $this->warn($old);
        }
        return $newName;
    }

    /**
     * @param int[] $tagIds
     */
    public function aroundDelete(TagCatalog $subject, callable $proceed, array $tagIds): int
    {
        $old = $this->tag->getNames($tagIds);
        $count = $proceed($tagIds);
        $this->warn($old);

        return $count;
    }

    /**
     * @param string[] $tags those that are gone
     */
    private function warn(array $tags): void
    {
        if ($tags === [] || !$this->authorization->isAllowed('MageOS_Workflows::view')) {
            return;
        }
        $keys = array_flip(array_map($this->tagNames->getKey(...), $tags));
        $connection = $this->resourceConnection->getConnection();
        $workflows = $connection->fetchAll($connection->select()->from(
            $this->resourceConnection->getTableName('mageos_workflow'),
            ['name', 'definition', 'conditions_serialized']
        )->order('name'));
        $found = [];
        foreach ($workflows as $workflow) {
            $used = $this->workflowTags->find((string) $workflow['definition'])
                + $this->workflowTags->find((string) $workflow['conditions_serialized']);
            $used = array_intersect_key($used, $keys);
            if ($used !== []) {
                $found[] = sprintf('%s (%s)', $workflow['name'], implode(', ', $used));
            }
        }
        if ($found === []) {
            return;
        }
        $names = implode('; ', array_slice($found, 0, self::MAX_NAMES));
        $this->messageManager->addWarningMessage((string) (count($found) > self::MAX_NAMES
            ? __('%1 workflows still use a tag that no longer exists. Change it there too: %2; …', count($found), $names)
            : __('These workflows still use a tag that no longer exists. Change it there too: %1', $names)));
    }
}

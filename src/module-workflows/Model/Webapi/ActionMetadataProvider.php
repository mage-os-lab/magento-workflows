<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Webapi;

use MageOS\Workflows\Api\ActionMetadataInterface;
use MageOS\Workflows\Api\ActionMetadataProviderInterface;
use MageOS\Workflows\Api\ConfigFieldTypesInterface;
use MageOS\Workflows\Api\DescribesActionInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Model\Action\ActionPermissions;
use MageOS\Workflows\Model\Action\ActionPool;
use Magento\Framework\AuthorizationInterface;

/**
 * GET /V1/workflows/meta/actions: projects the
 * DI-registered ActionPool to metadata DTOs for the canvas palette + config
 * panels. The display is ACL-filtered for convenience (an action whose
 * getAclResource() the current admin lacks is hidden), but this is never the
 * security gate — the save path re-authorizes every action code.
 */
class ActionMetadataProvider implements ActionMetadataProviderInterface
{
    private const FOR_PEOPLE = [
        ConfigFieldTypesInterface::MESSAGE,
        ConfigFieldTypesInterface::EMAIL_TEXT,
        ConfigFieldTypesInterface::MARKUP,
        ConfigFieldTypesInterface::PROMPT,
    ];

    public function __construct(
        private readonly ActionPool $actionPool,
        private readonly AuthorizationInterface $authorization
    ) {
    }

    /**
     * @inheritDoc
     */
    public function getActions(?string $entityType = null): array
    {
        $entityType = $entityType !== null && $entityType !== '' ? $entityType : null;

        $items = [];
        foreach ($this->actionPool->getMetadata($entityType) as $action) {
            $aclResource = $action->getAclResource();
            if (!ActionPermissions::allows($action, $aclResource, $this->authorization->isAllowed(...))) {
                continue;
            }
            $items[] = new ActionMetadataItem(
                $action->getCode(),
                $action->getLabel(),
                $action->getGroup(),
                array_values($action->getApplicableEntities()),
                (string) json_encode(self::getForm($action), JSON_UNESCAPED_SLASHES),
                $aclResource,
                (string) json_encode(
                    (object) ($action instanceof DescribesOutputInterface ? $action->getOutputFields() : []),
                    JSON_UNESCAPED_SLASHES
                ),
                $action instanceof DescribesActionInterface ? $action->getDescription() : ''
            );
        }
        return $items;
    }

    /**
     * With "content": "message" for a text that people read, "json" and so on for others. A field with
     * several lines that says nothing gets the values as they are.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function getForm(ActionMetadataInterface $action): array
    {
        $types = $action instanceof ConfigFieldTypesInterface ? $action->getConfigFieldTypes() : [];
        return array_map(static function (array $field) use ($types): array {
            $type = $types[$field['name'] ?? ''] ?? (($field['type'] ?? '') === 'textarea' ? 'text' : null);
            return $field + ($type === null ? [] : [
                'content' => in_array($type, self::FOR_PEOPLE, true) ? ConfigFieldTypesInterface::MESSAGE : $type,
            ]);
        }, array_values($action->getConfigForm()));
    }
}

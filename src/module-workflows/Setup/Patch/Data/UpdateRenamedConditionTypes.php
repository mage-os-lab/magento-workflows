<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Setup\Patch\Data;

use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;
use MageOS\Workflows\Model\Rule\ConditionTypeResolver;

/**
 * Stored workflows may still name condition classes that moved to the domain
 * packs. They are mapped at run time as well (waiting executions carry their
 * own copy of the definition), but the editor needs the current names.
 */
class UpdateRenamedConditionTypes implements DataPatchInterface
{
    public function __construct(
        private readonly ModuleDataSetupInterface $moduleDataSetup,
        private readonly ConditionTypeResolver $typeResolver
    ) {
    }

    /**
     * @inheritDoc
     */
    public function apply()
    {
        $connection = $this->moduleDataSetup->getConnection();
        $table = $this->moduleDataSetup->getTable('mageos_workflow');
        $rows = $connection->fetchAll(
            $connection->select()->from($table, ['workflow_id', 'conditions_serialized', 'definition'])
        );
        foreach ($rows as $row) {
            $update = array_diff_assoc([
                'conditions_serialized' => $this->typeResolver->normalizeSerialized($row['conditions_serialized']),
                'definition' => $this->typeResolver->normalizeDefinition((string) $row['definition']),
            ], $row);
            if ($update !== []) {
                $connection->update($table, $update, ['workflow_id = ?' => (int) $row['workflow_id']]);
            }
        }
        return $this;
    }

    /**
     * @inheritDoc
     */
    public static function getDependencies()
    {
        return [];
    }

    /**
     * @inheritDoc
     */
    public function getAliases()
    {
        return [];
    }
}

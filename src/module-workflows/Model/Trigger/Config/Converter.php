<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Trigger\Config;

use Magento\Framework\Config\ConverterInterface;

/**
 * Converts the merged workflow_triggers.xml DOM into the runtime array:
 *
 * [
 *   'triggers' => [
 *       'sales.order.status_changed' => [
 *           'event' => ..., 'entity' => 'sales_order', 'label' => ..., 'description' => ...,
 *           'group' => ..., 'resolver' => ..., 'document' => ..., 'id_field' => ..., // null when omitted
 *           'fields' => [['name' => 'from_status', 'label' => 'Previous status', 'sample' => 'pending'], ...],
 *       ],
 *   ],
 *   'entities' => [
 *       'sales_order' => ['type' => 'sales_order', 'label' => 'Order', 'fields' => [...]],
 *   ],
 * ]
 */
class Converter implements ConverterInterface
{
    /**
     * @param \DOMDocument $source
     * @return array{triggers: array<string, array<string, mixed>>, entities: array<string, array<string, mixed>>}
     */
    public function convert($source): array
    {
        $triggers = [];
        foreach ($source->getElementsByTagName('trigger') as $node) {
            /** @var \DOMElement $node */
            $event = $node->getAttribute('event');
            if ($event === '') {
                continue;
            }
            $triggers[$event] = [
                'event' => $event,
                'entity' => $node->getAttribute('entity'),
                'label' => $node->getAttribute('label'),
                'description' => $this->optionalAttribute($node, 'description'),
                'group' => $this->optionalAttribute($node, 'group'),
                'resolver' => $this->optionalAttribute($node, 'resolver'),
                'document' => $this->optionalAttribute($node, 'document'),
                'id_field' => $this->optionalAttribute($node, 'id_field'),
                'fields' => $this->fields($node),
            ];
        }

        $entities = [];
        foreach ($source->getElementsByTagName('entity') as $node) {
            /** @var \DOMElement $node */
            $entities[$node->getAttribute('type')] = [
                'type' => $node->getAttribute('type'),
                'label' => $node->getAttribute('label'),
                'fields' => $this->fields($node),
            ];
        }

        return ['triggers' => $triggers, 'entities' => $entities];
    }

    /**
     * @return array<int, array{name: string, label: string, sample: ?string}>
     */
    private function fields(\DOMElement $parent): array
    {
        $fields = [];
        foreach ($parent->getElementsByTagName('field') as $node) {
            /** @var \DOMElement $node */
            $fields[] = [
                'name' => $node->getAttribute('name'),
                'label' => $node->getAttribute('label'),
                'sample' => $this->optionalAttribute($node, 'sample'),
            ];
        }
        return $fields;
    }

    private function optionalAttribute(\DOMElement $node, string $name): ?string
    {
        $value = $node->getAttribute($name);

        return $value !== '' ? $value : null;
    }
}

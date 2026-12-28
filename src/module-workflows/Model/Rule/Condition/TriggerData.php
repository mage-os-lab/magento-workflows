<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Rule\Condition;

use Magento\Framework\DataObject;
use Magento\Rule\Model\Condition\Context;
use MageOS\Workflows\Model\Rule\Operators;

/**
 * A value of the event, by its path: "from_status", "payment.method" or "items.0.sku".
 *
 * Never loads anything: the old status is only in the event, not in the order. If there is no such
 * value, only "is not" and the like match. After a delay with revalidate_entity there is only the
 * record, so values of the event are missing then.
 */
class TriggerData extends AbstractWorkflowCondition
{
    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        array $data = []
    ) {
        parent::__construct($context, $data);
        $this->setType(self::class);
    }

    /**
     * Free-text dot-path — no fixed attribute option list
     *
     * @return $this
     */
    public function loadAttributeOptions()
    {
        $this->setAttributeOption([]);
        return $this;
    }

    /**
     * The raw dot-path, unless somebody knows its name
     *
     * @return string
     */
    public function getAttributeName()
    {
        return (string)($this->getData(self::KEY_FIELD_NAME) ?? $this->getAttribute());
    }

    /**
     * Text input instead of the core attribute select
     *
     * @return \Magento\Framework\Data\Form\Element\AbstractElement
     */
    public function getAttributeElement()
    {
        return $this->getForm()->addField(
            $this->getPrefix() . '__' . $this->getId() . '__attribute',
            'text',
            [
                'name' => $this->elementName . '[' . $this->getPrefix() . '][' . $this->getId() . '][attribute]',
                'value' => $this->getAttribute(),
                'value_name' => $this->getAttributeName(),
                'data-form-part' => $this->getFormName(),
            ]
        )->setRenderer(
            $this->_layout->getBlockSingleton(\Magento\Rule\Block\Editable::class)
        );
    }

    /**
     * What kind of value it is only shows in a run, so every comparison is offered
     *
     * @return array<string, string[]>
     */
    public function getDefaultOperatorInputByType()
    {
        return ['string' => array_keys(Operators::getLabels())] + parent::getDefaultOperatorInputByType();
    }

    /**
     * @return string
     */
    public function getInputType()
    {
        return 'string';
    }

    /**
     * @return string
     */
    public function getValueElementType()
    {
        return 'text';
    }

    /**
     * Dot-path resolution against the snapshot only — no hydration fallback
     *
     * @param DataObject $model
     */
    public function validate(DataObject $model): bool
    {
        $path = trim((string)$this->getAttribute());
        if ($path === '') {
            return false;
        }
        return (bool)$this->validateAttribute($this->resolvePath($model, $path));
    }

    /**
     * Resolve a dot-path against the model data with array traversal;
     * any missing segment yields null (negative-operators-only semantics)
     */
    private function resolvePath(DataObject $model, string $path): mixed
    {
        $segments = explode('.', $path);
        $root = (string)array_shift($segments);
        $value = $model->hasData($root) ? $model->getData($root) : null;
        foreach ($segments as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return null;
            }
            $value = $value[$segment];
        }
        return $value;
    }
}

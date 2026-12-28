<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Rule\Condition;

use Magento\Framework\DataObject;
use Magento\Rule\Model\Condition\Context;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Model\Rule\HydrationProviderInterface;
use MageOS\Workflows\Model\Rule\Operators;
use MageOS\Workflows\Model\Rule\ValueComparator;
use MageOS\Workflows\Model\Variable\VariableResolver;

/**
 * "Compare a value": any variable of the run against a value or another
 * variable. The way to look at the current item inside a loop.
 *
 * The attribute is the variable's path without braces (item.qty_ordered), the
 * value may contain placeholders ({{ trigger.grand_total }}).
 */
class CompareValue extends TriggerData
{
    private ?string $expected = null;

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly VariableResolver $variableResolver,
        array $data = []
    ) {
        parent::__construct($context, $data);
        $this->setType(self::class);
    }

    /**
     * @param DataObject $model
     */
    public function validate(DataObject $model): bool
    {
        $ctx = $model->getData(HydrationProviderInterface::KEY_CONTEXT);
        $path = trim((string) $this->getAttribute());
        if ($path === '' || !$ctx instanceof ExecutionContext) {
            return false;
        }
        $actual = $ctx->resolvePath($path);
        $isRecords = is_array($actual) && is_array(reset($actual));

        return $this->setChecked(
            match (true) {
                !$isRecords => $actual,
                count($actual) === 1 => (string) __('1 entry'),
                default => (string) __('%1 entries', count($actual)),
            },
            $this->compareWith($actual, $ctx)
        );
    }

    private function compareWith(mixed $actual, ExecutionContext $ctx): bool
    {
        $comparator = new ValueComparator($this->getShopFormat());
        $operator = (string) $this->getOperator();
        if (!Operators::needsValue($operator)) {
            return $comparator->isEmpty($actual) === ($operator !== Operators::NOT_EMPTY);
        }
        $expected = $this->getData('value');
        $this->expected = $this->variableResolver->resolve(is_scalar($expected) ? (string) $expected : '', $ctx);

        // Comparing with nothing never matches, not even "is not"
        return !Operators::isMissing($this->expected)
            && $comparator->matches($actual, $operator, $this->expected);
    }

    public function getExpected(): mixed
    {
        return $this->expected ?? parent::getExpected();
    }
}

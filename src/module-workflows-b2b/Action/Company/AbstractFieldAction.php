<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsB2b\Action\Company;

use Magento\Framework\Exception\LocalizedException;
use MageOS\B2BCompany\Api\CompanyRepositoryInterface;
use MageOS\B2BCompany\Model\Company;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\WorkflowsB2b\Model\CompanyFields;

/**
 * What setting and clearing a company field have in common
 */
abstract class AbstractFieldAction extends AbstractCompanyAction
{
    public function __construct(
        CompanyRepositoryInterface $companyRepository,
        protected readonly CompanyFields $companyFields
    ) {
        parent::__construct($companyRepository);
    }

    public function getOutputFields(): array
    {
        return [
            'value' => (string) __('New value'),
            'previous_value' => (string) __('Previous value'),
        ];
    }

    /**
     * @param array<string, string> $fields code => label
     * @return array<string, mixed> getConfigForm() field
     */
    protected function getFieldChoice(array $fields): array
    {
        $options = [];
        foreach ($fields as $code => $label) {
            $options[] = ['value' => $code, 'label' => $label];
        }
        return [
            'name' => 'field',
            'label' => (string) __('Field'),
            'type' => 'select',
            'required' => true,
            'options' => $options,
        ];
    }

    protected function change(
        ExecutionContextInterface $ctx,
        string $field,
        ?string $value,
        bool $simulate
    ): ActionResultInterface {
        $company = $this->loadCompany($ctx);
        /** @var Company $company */
        $label = $this->companyFields->getFields()[$field] ?? null;
        if ($label === null) {
            return ActionResult::failure(
                (string) __('Companies in your shop have no field "%1" any more. Choose another one in this step.', $field)
            );
        }
        $name = (string) $company->getName();
        $previous = $company->getData($field);
        if ((string) $previous === (string) $value) {
            return ActionResult::skipped((string) ($value === null
                ? __('"%1" of %2 is already empty', $label, $name)
                : __('"%1" of %2 already has this value', $label, $name)));
        }
        try {
            $this->companyFields->set($company, $field, $value);
        } catch (LocalizedException $e) {
            return ActionResult::failure($e->getMessage());
        }
        $output = [
            'value' => $this->companyFields->format($field, $value),
            'previous_value' => $this->companyFields->format($field, $previous),
        ];
        if ($simulate) {
            return $this->simulated((string) ($value === null
                ? __('Clear "%1" of %2', $label, $name)
                : __('Set "%1" of %2 to "%3"', $label, $name, $output['value'])), $output);
        }
        try {
            $this->companyRepository->save($company);
        } catch (\Exception $e) {
            return $this->saveFailed($e->getMessage(), $e);
        }
        return ActionResult::success($output);
    }
}

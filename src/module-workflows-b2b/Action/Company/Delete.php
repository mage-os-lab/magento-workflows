<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsB2b\Action\Company;

use Magento\Framework\Exception\NoSuchEntityException;
use MageOS\B2BCompany\Api\Data\CompanyInterface;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Model\Action\ActionResult;

/**
 * company.delete: deletes a company for good. Needs its own permission and a
 * confirmation in the step. A company that is already gone counts as done.
 */
class Delete extends AbstractCompanyAction
{
    public function getCode(): string
    {
        return 'company.delete';
    }

    public function getLabel(): string
    {
        return (string) __('Delete Company');
    }

    public function getDescription(): string
    {
        return (string) __('Deletes a company with its addresses. The accounts and orders of its members stay.');
    }

    public function getAclResource(): ?string
    {
        return 'MageOS_Workflows::action_company_delete';
    }

    public function getConfigForm(): array
    {
        return [
            [
                'name' => 'confirm',
                'label' => (string) __('Yes, delete the company for good'),
                'type' => 'boolean',
                'required' => true,
                'help' => (string) __('This can\'t be undone.'),
            ],
        ];
    }

    public function getOutputFields(): array
    {
        return ['name' => (string) __('Name of the deleted company')];
    }

    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $company = $this->prepare($ctx, $config);
        if ($company instanceof ActionResult) {
            return $company;
        }
        try {
            $this->companyRepository->delete($company);
        } catch (\Exception $e) {
            return $this->saveFailed($e->getMessage(), $e);
        }
        return ActionResult::success(['name' => (string) $company->getName()]);
    }

    public function simulate(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $company = $this->prepare($ctx, $config);

        return $company instanceof ActionResult
            ? $company
            : $this->simulated(
                (string) __('Delete the company %1 for good', $company->getName()),
                ['name' => (string) $company->getName()]
            );
    }

    /**
     * @param array<string, mixed> $config
     */
    private function prepare(ExecutionContextInterface $ctx, array $config): CompanyInterface|ActionResult
    {
        if (!$this->boolConfig($config, 'confirm')) {
            return ActionResult::failure((string) __(
                'Nothing was deleted. Turn on "Yes, delete the company for good" in this step first.'
            ));
        }
        try {
            return $this->companyRepository->get($ctx->getEntityId());
        } catch (NoSuchEntityException) {
            return ActionResult::skipped((string) __('Company %1 is already deleted', $ctx->getEntityId()));
        }
    }
}

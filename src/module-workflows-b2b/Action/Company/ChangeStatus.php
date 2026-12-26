<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsB2b\Action\Company;

use MageOS\B2BCompany\Api\CompanyRepositoryInterface;
use MageOS\B2BCompany\Api\Data\CompanyInterface;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\WorkflowsB2b\Model\CompanyData;
use MageOS\WorkflowsB2b\Model\CompanyOptions;

/**
 * company.change_status: approves, rejects or blocks a company
 */
class ChangeStatus extends AbstractCompanyAction
{
    public function __construct(
        CompanyRepositoryInterface $companyRepository,
        private readonly CompanyOptions $options
    ) {
        parent::__construct($companyRepository);
    }

    public function getCode(): string
    {
        return 'company.change_status';
    }

    public function getLabel(): string
    {
        return (string) __('Change Company Status');
    }

    public function getDescription(): string
    {
        return (string) __('Approves, rejects or blocks a company.');
    }

    public function getConfigForm(): array
    {
        return [
            [
                'name' => 'status',
                'label' => (string) __('New status'),
                'type' => 'select',
                'required' => true,
                'step_title' => (string) __('Change Company Status to %1'),
                'options' => $this->options->getStatuses(),
            ],
        ];
    }

    public function getOutputFields(): array
    {
        return [
            'name' => (string) __('Company name'),
            'status' => (string) __('New status'),
            'previous_status' => (string) __('Previous status'),
        ];
    }

    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $prepared = $this->prepare($ctx, $config);
        if ($prepared instanceof ActionResult) {
            return $prepared;
        }
        [$company, $output] = $prepared;
        try {
            $company->setStatus((int) array_search($output['status'], CompanyData::STATUSES, true));
            $this->companyRepository->save($company);
        } catch (\Exception $e) {
            return $this->saveFailed($e->getMessage(), $e);
        }
        return ActionResult::success($output);
    }

    public function simulate(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $prepared = $this->prepare($ctx, $config);
        if ($prepared instanceof ActionResult) {
            return $prepared;
        }
        $output = $prepared[1];
        return $this->simulated((string) __(
            'Change the status of %1 from "%2" to "%3"',
            $output['name'],
            $this->options->getStatusLabel($output['previous_status']),
            $this->options->getStatusLabel($output['status'])
        ), $output);
    }

    /**
     * @param array<string, mixed> $config
     * @return array{0: CompanyInterface, 1: array{name: string, status: string, previous_status: string}}|ActionResult
     */
    private function prepare(ExecutionContextInterface $ctx, array $config): array|ActionResult
    {
        $status = $this->stringConfig($config, 'status');
        if ($status === null) {
            return $this->missingConfig('status');
        }
        if (!in_array($status, CompanyData::STATUSES, true)) {
            return ActionResult::failure((string) __('A company has no status "%1".', $status));
        }
        $company = $this->loadCompany($ctx);
        $previous = CompanyData::STATUSES[$company->getStatus()] ?? (string) $company->getStatus();
        $name = (string) $company->getName();
        if ($previous === $status) {
            return ActionResult::skipped(
                (string) __('%1 already has the status "%2"', $name, $this->options->getStatusLabel($status))
            );
        }
        return [$company, ['name' => $name, 'status' => $status, 'previous_status' => $previous]];
    }
}

<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsB2b\Action\Company;

use Magento\Framework\Exception\NoSuchEntityException;
use MageOS\B2BCompany\Api\CompanyRepositoryInterface;
use MageOS\B2BCompany\Api\Data\CompanyInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Model\Action\AbstractAction;
use MageOS\Workflows\Model\Action\MissingRecordException;
use MageOS\WorkflowsB2b\Model\CompanyData;

/**
 * What all company steps share.
 */
abstract class AbstractCompanyAction extends AbstractAction implements
    SimulateableActionInterface,
    DescribesOutputInterface
{
    public function __construct(
        protected readonly CompanyRepositoryInterface $companyRepository
    ) {
    }

    public function getGroup(): string
    {
        return (string) __('Companies');
    }

    public function getApplicableEntities(): array
    {
        return [CompanyData::ENTITY_TYPE];
    }

    /**
     * The company the workflow runs on, or the current item of a loop
     *
     * @throws MissingRecordException
     */
    protected function loadCompany(ExecutionContextInterface $ctx): CompanyInterface
    {
        try {
            return $this->companyRepository->get($ctx->getEntityId());
        } catch (NoSuchEntityException) {
            throw new MissingRecordException((string) __('Company %1 no longer exists.', $ctx->getEntityId()));
        }
    }
}

<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Action;

use Magento\Framework\Exception\NoSuchEntityException;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\BatchCapableActionInterface;
use MageOS\Workflows\Api\ChecksConfigInterface;
use MageOS\Workflows\Api\ConfigFieldTypesInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\ReturnsRecordsInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Api\SummarizesResultInterface;
use MageOS\Workflows\Model\Report\Ranking;
use MageOS\Workflows\Model\Search\SearchException;

/**
 * Read-only groups are usable as a table, conditions or a loop. A row is
 * an aggregate and has no entity ID that a write action could act on.
 */
abstract class GroupedReport extends AbstractAction implements
    ReturnsRecordsInterface,
    SimulateableActionInterface,
    BatchCapableActionInterface,
    ConfigFieldTypesInterface,
    ChecksConfigInterface,
    SummarizesResultInterface
{
    /** @return array<string, string> */
    abstract protected function groups(): array;

    /** @return array<string, string> */
    abstract protected function metrics(): array;

    abstract protected function mayRead(): bool;

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     * @throws SearchException
     */
    abstract protected function report(ExecutionContextInterface $ctx, array $config): array;

    public function getGroup(): string
    {
        return (string) __('Get Data');
    }

    public function getRecordType(): string
    {
        return '';
    }

    public function getConfigFieldTypes(): array
    {
        return ['conditions' => self::CONDITIONS];
    }

    public function getConfigForm(): array
    {
        return Ranking::fields($this->groups(), $this->metrics());
    }

    public function getOutputFields(): array
    {
        return Ranking::outputs();
    }

    public function getRecordFields(): array
    {
        return [
            'label' => (string) __('Group name'),
            'key' => (string) __('Group value'),
        ] + $this->metrics();
    }

    public function findConfigProblems(array $config): array
    {
        $errors = Ranking::problems($config, $this->groups(), $this->metrics());
        if (isset($config['conditions']) && !is_string($config['conditions'])) {
            $errors['conditions'] = (string) __('Check the conditions for the report.');
        }
        return $errors;
    }

    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        if (!$this->mayRead()) {
            return ActionResult::failure((string) __('You don\'t have the permission to see these records.'));
        }
        $problems = $this->findConfigProblems($config);
        if ($problems !== []) {
            return ActionResult::failure(reset($problems));
        }
        try {
            return ActionResult::success($this->report($ctx, $config));
        } catch (NoSuchEntityException) {
            return ActionResult::failure((string) __('A record needed by the report no longer exists. Check the websites.'));
        } catch (SearchException $e) {
            return ActionResult::failure($e->getMessage());
        }
    }

    public function simulate(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        $result = $this->execute($ctx, $config);
        return $result->isFailure() ? $result : $this->simulated(
            $this->summarizeResult($result->getOutput()),
            $result->getOutput()
        );
    }

    public function summarizeResult(array $output): string
    {
        if (!isset($output['count'], $output['total'])) {
            return '';
        }
        if (!$output['count']) {
            return (string) __('No groups matched the report.');
        }
        return (string) __('Returned %1 of %2 groups.', $output['count'], $output['total']);
    }
}

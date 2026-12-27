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
use MageOS\Workflows\Api\ConfiguredRecordsInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Api\SummarizesResultInterface;
use MageOS\Workflows\Model\Report\Ranking;
use MageOS\Workflows\Model\Report\ReportQuery;
use MageOS\Workflows\Model\Search\SearchException;

/**
 * Read-only groups are usable as a table, conditions or a loop. A row is
 * an aggregate and has no entity ID that a write action could act on.
 */
abstract class GroupedReport extends AbstractAction implements
    ConfiguredRecordsInterface,
    SimulateableActionInterface,
    BatchCapableActionInterface,
    ConfigFieldTypesInterface,
    ChecksConfigInterface,
    SummarizesResultInterface
{
    protected function queryLanguage(): ?ReportQuery
    {
        return null;
    }

    protected function queryFilterProblem(string $conditions): ?string
    {
        return null;
    }

    /** @param array<string, mixed> $config */
    protected function usesQuery(array $config): bool
    {
        return ($config['report_mode'] ?? '') === 'query';
    }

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
        return ['conditions' => self::CONDITIONS, 'query' => self::LITERAL];
    }

    public function getConfigForm(): array
    {
        return $this->reportFields();
    }

    /**
     * @param list<array<string, mixed>> $dates
     * @return list<array<string, mixed>>
     */
    protected function reportFields(array $dates = []): array
    {
        $fields = [...Ranking::fields($this->groups(), $this->metrics()), ...$dates];
        return $this->queryLanguage()?->form($fields) ?? $fields;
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

    public function getConfiguredRecordFields(array $config): array
    {
        if (!$this->usesQuery($config)) {
            return $this->getRecordFields();
        }
        return $this->getQueryColumns($config)['fields'];
    }

    /**
     * @param array<string, mixed> $config
     * @return array{fields: array<string, string>, money: list<string>}
     */
    public function getQueryColumns(array $config): array
    {
        try {
            $plan = $this->queryLanguage()?->parse($config, new \DateTimeImmutable('today'));
            return [
                'fields' => $plan?->fields($this->groups(), $this->metrics()) ?? [],
                'money' => $plan?->moneyColumns() ?? [],
            ];
        } catch (SearchException) {
            return ['fields' => [], 'money' => []];
        }
    }

    public function findConfigProblems(array $config): array
    {
        if ($this->usesQuery($config)) {
            $language = $this->queryLanguage();
            if ($language === null) {
                return ['report_mode' => (string) __('Use the settings for this report.')];
            }
            try {
                $plan = $language->parse($config, new \DateTimeImmutable('today'));
                $problem = $this->queryFilterProblem($plan->settings['conditions']);
                return $problem !== null ? ['query' => $problem] : [];
            } catch (SearchException $e) {
                return ['query' => $e->getMessage()];
            }
        }
        if (($config['report_mode'] ?? 'fields') !== 'fields') {
            return ['report_mode' => (string) __('Choose how to build this report.')];
        }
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
            return ActionResult::success($this->report($ctx, ['time_series' => false] + $config));
        } catch (NoSuchEntityException) {
            return ActionResult::failure((string) __('A record needed by the report no longer exists. Check the websites.'));
        } catch (SearchException $e) {
            return ActionResult::failure($e->getMessage());
        }
    }

    /**
     * Resolve dates and select columns with the same scope as the underlying report.
     *
     * @param array<string, mixed> $config
     * @param \Closure(array<string, mixed>): array<string, mixed> $read
     * @return array<string, mixed>
     */
    protected function selectColumns(array $config, \DateTimeZone $zone, \Closure $read): array
    {
        if (!$this->usesQuery($config)) {
            return $read($config);
        }
        $language = $this->queryLanguage();
        if ($language === null) {
            throw new SearchException((string) __('Use the settings for this report.'));
        }
        $plan = $language->parse($config, new \DateTimeImmutable('today', $zone));
        return $plan->project($read($plan->settings + $config));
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
        if (!$output['count'] && $output['total']) {
            return (string) __('No rows on this page. Reduce OFFSET to see the %1 matching groups.', $output['total']);
        }
        if (!$output['count']) {
            return (string) __('No groups matched the report.');
        }
        return (string) __('Returned %1 of %2 groups.', $output['count'], $output['total']);
    }
}

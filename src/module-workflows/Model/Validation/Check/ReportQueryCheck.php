<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Validation\Check;

use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Action\GroupedReport;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\DryRun\SimulationContextFactory;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\Workflows\Model\Validation\ValidationSubject;

/** Check literal queries against the proposed websites before a workflow goes live. */
class ReportQueryCheck implements CheckInterface
{
    public const CODE = 'REPORT_QUERY_FAILED';

    public function __construct(
        private readonly ActionPool $actions,
        private readonly SimulationContextFactory $contexts
    ) {
    }

    /** @inheritDoc */
    public function check(ValidationSubject $subject, ValidationContext $context): array
    {
        $messages = [];
        $trials = [];
        $preview = null;
        foreach ($subject->getDefinition()?->getSteps() ?? [] as $key => $step) {
            $config = (array) ($step['config'] ?? []);
            if (($step['type'] ?? '') !== Definition::STEP_ACTION || ($config['report_mode'] ?? '') !== 'query') {
                continue;
            }
            $code = (string) ($step['action'] ?? '');
            $report = $this->actions->has($code) ? $this->actions->get($code) : null;
            if (!$report instanceof GroupedReport) {
                continue;
            }

            // Never drop a record-dependent filter or invent a trigger record to make it run.
            $conditions = (string) ($config['conditions'] ?? '');
            if (str_contains($conditions, '{{') || str_contains($conditions, '{%')) {
                continue;
            }
            if ($preview === null) {
                $preview = $this->contexts->create(0, (string) $subject->getEntityType(), 0, 0, [], '');
                $preview->setPreviewWebsites($subject->getWebsiteIds());
            }
            ksort($config);
            $request = json_encode([$code, $config], JSON_THROW_ON_ERROR);
            if (!array_key_exists($request, $trials)) {
                try {
                    $result = $report->simulate($preview, $config);
                    $trials[$request] = $result->isFailure() ? (string) $result->getError() : null;
                } catch (\Exception) {
                    $trials[$request] = (string) __('The report could not run. Preview the query and try again.');
                }
            }
            if ($trials[$request] !== null) {
                $messages[] = ValidationMessage::error(self::CODE, $trials[$request], (string) $key, field: 'query');
            }
        }
        return $messages;
    }
}

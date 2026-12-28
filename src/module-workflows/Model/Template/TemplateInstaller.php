<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Template;

use Magento\Framework\Exception\LocalizedException;
use MageOS\Workflows\Model\Import\WorkflowImporter;
use MageOS\Workflows\Model\Secrets\SecretReferences;
use MageOS\Workflows\Model\Variable\SecretsProviderInterface;
use Psr\Log\LoggerInterface;

/**
 * Turns a template into a workflow. Nothing is stored before everything is checked:
 *
 *  1. the file and what it needs (CompatibilityChecker)
 *  2. the values from the form (ParameterEngine)
 *  3. the workflow itself. It goes through WorkflowImporter like any other import,
 *     with the same checks and permissions, and is never switched on.
 *  4. which template it came from
 *  5. the secrets, last: a workflow without them only can't run yet, but secrets
 *     without a workflow would be left over. If one can't be stored, the result says
 *     so.
 */
class TemplateInstaller
{
    /** Template envelope format tag — a thin layer over the export envelope. */
    public const FORMAT = 'mageos-workflow-template/1';

    public function __construct(
        private readonly TemplateSourceInterface $templateSource,
        private readonly CompatibilityChecker $compatibilityChecker,
        private readonly ParameterEngine $parameterEngine,
        private readonly WorkflowImporter $workflowImporter,
        private readonly InstallProvenance $provenance,
        private readonly SecretsProviderInterface $secretsProvider,
        private readonly LoggerInterface $logger,
        private readonly SecretReferences $secretReferences,
        private readonly TemplateTexts $texts
    ) {
    }

    /**
     * @throws LocalizedException on an unknown/incompatible template, a
     *         parameter/substitution failure, or a failed save
     */
    public function install(TemplateInstallRequest $request): TemplateInstallResult
    {
        $envelope = $this->decode($this->templateSource->get($request->getCode()));
        [$template, $workflow] = $this->splitEnvelope($envelope);
        $summary = TemplateSummary::fromTemplateNode($template);

        $compat = $this->compatibilityChecker->check($summary, $request->getLocale());
        if (!$compat->isCompatible()) {
            throw new LocalizedException(__(
                'This template cannot be installed on this store: %1',
                implode(' ', $compat->getMessages())
            ));
        }

        $this->assertMayCreate(array_map('strval', array_keys($request->getSecretsToCreate())));

        $substituted = $this->parameterEngine->apply(
            $this->texts->translate($workflow),
            $summary->getParameters(),
            $request->getParameters()
        );

        // Lift into the synthetic export envelope for the shared import path.
        $exportEnvelope = ['format' => WorkflowImporter::FORMAT] + $substituted;

        // The save. If it throws, nothing below runs — no provenance, no secrets.
        $importResult = $this->workflowImporter->import(
            $exportEnvelope,
            $request->getAuthMode(),
            $request->getStatus()
        );
        $workflowId = (int) $importResult->getWorkflow()->getWorkflowId();

        $provenanceId = $this->provenance->record(
            $workflowId,
            $summary->getCode(),
            $summary->getVersion(),
            $request->getParameters(),
            $request->getInstalledBy()
        );

        [$created, $failures] = $this->createSecrets($request->getSecretsToCreate());

        return new TemplateInstallResult(
            $importResult,
            $provenanceId,
            $summary->getCode(),
            $summary->getVersion(),
            $created,
            $failures
        );
    }

    /**
     * Other workflows may use a key that is already there, so it is never replaced
     *
     * @param string[] $names
     * @throws LocalizedException
     */
    private function assertMayCreate(array $names): void
    {
        if ($names === []) {
            return;
        }
        $this->secretReferences->assertMayStore();
        $existing = array_map('mb_strtolower', $this->secretsProvider->listKeys());
        foreach ($names as $name) {
            if (in_array(mb_strtolower($name), $existing, true)) {
                throw new LocalizedException(__(
                    'There is already a password or key called "%1". Leave its value empty to use it, or choose'
                    . ' another name.',
                    $name
                ));
            }
        }
    }

    /**
     * @param array<string, string> $secretsToCreate
     * @return array{0: string[], 1: array<string, string>} [created keys, key => error]
     */
    private function createSecrets(array $secretsToCreate): array
    {
        $created = [];
        $failures = [];
        foreach ($secretsToCreate as $key => $value) {
            $key = (string) $key;
            if ($key === '') {
                continue;
            }
            try {
                $this->secretsProvider->set($key, (string) $value);
                $created[] = $key;
            } catch (\Throwable $e) {
                $failures[$key] = $e->getMessage();
                $this->logger->error(sprintf(
                    'Template install: deferred secret "%s" could not be created: %s',
                    $key,
                    $e->getMessage()
                ));
            }
        }
        return [$created, $failures];
    }

    /**
     * @return array<string, mixed>
     * @throws LocalizedException
     */
    private function decode(string $rawJson): array
    {
        $decoded = json_decode($rawJson, true);
        if (!is_array($decoded)) {
            throw new LocalizedException(__('The workflow template is not a JSON object.'));
        }
        return $decoded;
    }

    /**
     * Validate the envelope shape and split it into [template, workflow] nodes.
     *
     * @param array<string, mixed> $envelope
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}
     * @throws LocalizedException
     */
    private function splitEnvelope(array $envelope): array
    {
        $format = $envelope['format'] ?? null;
        if ($format !== self::FORMAT) {
            throw new LocalizedException(__(
                'Unsupported template format "%1"; expected "%2".',
                (string) $format,
                self::FORMAT
            ));
        }
        $template = $envelope['template'] ?? null;
        if (!is_array($template) || ($template['code'] ?? '') === '') {
            throw new LocalizedException(__('The template envelope is missing its "template" object.'));
        }
        $workflow = $envelope['workflow'] ?? null;
        if (!is_array($workflow)) {
            throw new LocalizedException(__('The template envelope is missing its "workflow" object.'));
        }
        return [$template, $workflow];
    }
}

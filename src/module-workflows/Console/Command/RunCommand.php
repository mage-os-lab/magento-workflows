<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */

declare(strict_types=1);

namespace MageOS\Workflows\Console\Command;

use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Console\Cli;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Serialize\SerializerInterface;
use MageOS\Workflows\Api\Data\ValidationMessageInterface;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\DispatcherInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Model\DryRun\DryRunRequest;
use MageOS\Workflows\Model\DryRun\DryRunService;
use MageOS\Workflows\Model\DryRun\Trace;
use MageOS\Workflows\Model\Rule\HydrationProviderInterface;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Starts a workflow by hand (docs/05-triggers.md#manual-triggers), or with --dry-run shows in a
 * table what it would do.
 */
class RunCommand extends Command
{
    private const ARG_WORKFLOW_ID = 'workflow_id';
    private const OPT_ENTITY_ID = 'entity-id';
    private const OPT_PAYLOAD = 'payload';
    private const OPT_DRY_RUN = 'dry-run';

    public function __construct(
        private readonly DispatcherInterface $dispatcher,
        private readonly SerializerInterface $serializer,
        private readonly DryRunService $dryRunService,
        private readonly WorkflowRepositoryInterface $workflowRepository,
        private readonly State $appState,
        private readonly HydrationProviderInterface $hydrationProvider,
        ?string $name = null
    ) {
        parent::__construct($name);
    }

    protected function configure(): void
    {
        $this->setName('workflow:run')
            ->setDescription('Manually dispatch a workflow execution (trigger_type=manual).')
            ->addArgument(self::ARG_WORKFLOW_ID, InputArgument::REQUIRED, 'Workflow ID to dispatch')
            ->addOption(
                self::OPT_ENTITY_ID,
                null,
                InputOption::VALUE_REQUIRED,
                'Subject entity ID placed into the manual trigger payload'
            )
            ->addOption(
                self::OPT_PAYLOAD,
                null,
                InputOption::VALUE_REQUIRED,
                'Extra trigger payload as a JSON object, merged with entity_id',
                '{}'
            )
            ->addOption(
                self::OPT_DRY_RUN,
                null,
                InputOption::VALUE_NONE,
                'Preview the saved workflow against the entity without dispatching (no side effects)'
            );
        parent::configure();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $workflowId = (int) $input->getArgument(self::ARG_WORKFLOW_ID);

        $entityIdOption = $input->getOption(self::OPT_ENTITY_ID);
        if ($entityIdOption === null && $this->runsWithoutRecord($workflowId)) {
            $entityIdOption = 0;
        }
        if ($entityIdOption === null || $entityIdOption === '' || !is_numeric($entityIdOption)) {
            $output->writeln('<error>--entity-id is required and must be numeric</error>');
            return Cli::RETURN_FAILURE;
        }
        $entityId = (int) $entityIdOption;

        $payloadJson = (string) $input->getOption(self::OPT_PAYLOAD);
        try {
            $payload = $this->serializer->unserialize($payloadJson);
        } catch (\InvalidArgumentException $e) {
            $output->writeln(sprintf('<error>--payload is not valid JSON: %s</error>', $e->getMessage()));
            return Cli::RETURN_FAILURE;
        }
        if (!is_array($payload)) {
            $output->writeln('<error>--payload must be a JSON object</error>');
            return Cli::RETURN_FAILURE;
        }

        if ($input->getOption(self::OPT_DRY_RUN)) {
            // Like in a queue consumer. Magento can't load everything without an area.
            return $this->appState->emulateAreaCode(
                Area::AREA_GLOBAL,
                fn (): int => $this->executeDryRun($workflowId, $entityId, $payload, $output)
            );
        }

        if ($entityId > 0) {
            $payload['entity_id'] = $entityId;
            $payload += $this->getStoreOf($workflowId, $entityId);
        }

        $execution = $this->dispatcher->dispatch(
            $workflowId,
            $payload,
            WorkflowInterface::TRIGGER_TYPE_MANUAL
        );

        if ($execution === null) {
            $output->writeln('suppressed/skipped');
            return Cli::RETURN_SUCCESS;
        }

        $output->writeln($execution->getUuid());
        return Cli::RETURN_SUCCESS;
    }

    /**
     * Emails, waiting times and the websites of a workflow depend on the store of the record
     *
     * @return array{store_id?: int}
     */
    private function getStoreOf(int $workflowId, int $entityId): array
    {
        try {
            $entityType = $this->workflowRepository->getById($workflowId)->getEntityType();
        } catch (NoSuchEntityException $e) {
            return [];
        }
        $record = $this->appState->emulateAreaCode(
            Area::AREA_GLOBAL,
            fn () => $this->hydrationProvider->getEntity($entityType, $entityId)
        );
        $storeId = (int) $record?->getData('store_id');

        return $storeId > 0 ? ['store_id' => $storeId] : [];
    }

    private function runsWithoutRecord(int $workflowId): bool
    {
        try {
            return $this->workflowRepository->getById($workflowId)->getEntityType()
                === WorkflowInterface::ENTITY_TYPE_NONE;
        } catch (NoSuchEntityException $e) {
            return false;
        }
    }

    /**
     * Preview a saved workflow (by id only) and render the trace as a table.
     *
     * @param array<string, mixed> $payload
     */
    private function executeDryRun(int $workflowId, int $entityId, array $payload, OutputInterface $output): int
    {
        try {
            $workflow = $this->workflowRepository->getById($workflowId);
        } catch (NoSuchEntityException $e) {
            $output->writeln(sprintf('<error>There is no workflow with the ID %d.</error>', $workflowId));
            return Cli::RETURN_FAILURE;
        }

        $trace = $this->dryRunService->run(new DryRunRequest(
            $workflow->getDefinition(),
            $workflow->getConditionsSerialized(),
            $workflow->getEntityType(),
            $entityId,
            null,
            (int) $workflow->getWorkflowId(),
            $workflow->getName(),
            $workflow->getFanOut(),
            $workflow->getTriggerType(),
            $workflow->getTriggerRef(),
            $payload,
            $workflow->getWebsiteIds()
        ));

        return $this->renderTrace($trace, $output);
    }

    private function renderTrace(Trace $trace, OutputInterface $output): int
    {
        foreach ($trace->getValidation() as $message) {
            $tag = $message->getSeverity() === ValidationMessageInterface::SEVERITY_ERROR ? 'error' : 'comment';
            $output->writeln(sprintf('<%s>%s: %s</%s>', $tag, $message->getCode(), ValidationMessage::toText($message), $tag));
        }

        if ($trace->hasErrors()) {
            return Cli::RETURN_FAILURE;
        }

        if ($trace->isSkipped()) {
            $output->writeln('<comment>Workflow would be skipped: root conditions did not match this entity.</comment>');
            return Cli::RETURN_SUCCESS;
        }

        if ($trace->getSteps() === []) {
            $output->writeln('<comment>The workflow has no steps to run.</comment>');
            return Cli::RETURN_SUCCESS;
        }

        $table = new Table($output);
        $table->setHeaders(['Step', 'Type', 'Status', 'Would / Summary', 'Edge']);
        foreach ($trace->getSteps() as $step) {
            $table->addRow([
                $step->getStepKey(),
                $step->getType(),
                $step->getStatus()->value,
                (string) ($step->getWould() ?? ''),
                (string) ($step->getEdgeTaken() ?? ''),
            ]);
        }
        $table->render();

        if ($trace->isTruncated()) {
            $output->writeln('<comment>Trace truncated at the step-visit cap; some paths were not explored.</comment>');
        }

        return Cli::RETURN_SUCCESS;
    }
}

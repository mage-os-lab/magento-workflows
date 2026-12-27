<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\DryRun;

use Magento\Framework\Exception\LocalizedException;
use MageOS\Workflows\Api\PreviewsEmailInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Execution\ExecutionContext;
use MageOS\Workflows\Model\Variable\VariableResolver;

/**
 * The email of one step, complete and with real values. Nothing is sent.
 */
class EmailPreview
{
    /** What a code looks like that only a real run creates */
    private const SAMPLE_CODE = 'SAVE-1234';

    /**
     * @param VariableResolver $variableResolver the one that hides stored keys
     */
    public function __construct(
        private readonly DryRunService $dryRunService,
        private readonly ActionPool $actionPool,
        private readonly VariableResolver $variableResolver
    ) {
    }

    /**
     * @return array{to: string, subject: string, html: string, notes: string[]} notes say what is only an example
     * @throws LocalizedException
     * @throws \InvalidArgumentException when the workflow or a text in it can't be read
     */
    public function create(DryRunRequest $request, string $stepKey): array
    {
        $definition = Definition::fromJson($request->getDefinitionJson());
        $step = $definition->hasStep($stepKey) ? $definition->getStep($stepKey) : [];
        $code = (string) ($step['action'] ?? '');
        $action = $this->actionPool->has($code) ? $this->actionPool->get($code) : null;
        if (!$action instanceof PreviewsEmailInterface) {
            throw new LocalizedException(__('This step has no email to show.'));
        }
        $ctx = $this->dryRunService->getContextAt($request, $stepKey);
        $hasSampleCode = $this->fillCodes($ctx);
        $email = $action->previewEmail(
            $ctx,
            $this->variableResolver->resolveActionConfig($action, (array) ($step['config'] ?? []), $ctx)
        );
        $isShown = $hasSampleCode && str_contains($email['subject'] . $email['html'], self::SAMPLE_CODE);

        return $email + ['notes' => $isShown
            ? [(string) __('%1 is only an example. Everybody gets a code of their own.', self::SAMPLE_CODE)]
            : []];
    }

    /**
     * "[New coupon code]" would look like a mistake in an email
     */
    private function fillCodes(ExecutionContext $ctx): bool
    {
        $isFilled = false;
        foreach ($ctx->getSteps() as $stepKey => $output) {
            if (is_string($output['coupon_code'] ?? null) && str_starts_with($output['coupon_code'], '[')) {
                $ctx->setStepOutput((string) $stepKey, ['coupon_code' => self::SAMPLE_CODE] + $output);
                $isFilled = true;
            }
        }
        return $isFilled;
    }

    /**
     * @return array<string, true> the actions with an email to show, by code
     */
    public function getActionCodes(): array
    {
        $codes = [];
        foreach ($this->actionPool->getMetadata() as $action) {
            if ($action instanceof PreviewsEmailInterface) {
                $codes[$action->getCode()] = true;
            }
        }
        return $codes;
    }
}

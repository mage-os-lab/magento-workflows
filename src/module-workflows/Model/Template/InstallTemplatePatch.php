<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Template;

use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Model\Validation\ValidationContext;

/**
 * Installs a template from a data patch.
 *
 * Inject this into a Setup\Patch\Data\* patch and call forTemplate() in its
 * apply():
 *
 *   public function apply(): void
 *   {
 *       $this->installTemplatePatch->forTemplate('abandoned-cart-recovery-coupon', [
 *           'reminder_wait' => 'PT4H',
 *           'coupon_rule_id' => '7',
 *       ]);
 *   }
 *
 * Nobody's permissions are checked, like with an import on the command line. The
 * workflow is switched off, somebody has to look at it first.
 */
class InstallTemplatePatch
{
    public function __construct(
        private readonly TemplateInstaller $templateInstaller,
        private readonly State $appState
    ) {
    }

    /**
     * @param array<string, mixed> $parameters
     */
    public function forTemplate(
        string $code,
        array $parameters = [],
        bool $shadow = false
    ): TemplateInstallResult {
        $request = new TemplateInstallRequest(
            $code,
            $parameters,
            $shadow ? WorkflowInterface::STATUS_SHADOW : WorkflowInterface::STATUS_DISABLED,
            ValidationContext::MODE_SYSTEM,
            'data-patch'
        );
        // The checks load records, and Magento can't load every record without an area
        return $this->appState->emulateAreaCode(
            Area::AREA_GLOBAL,
            fn (): TemplateInstallResult => $this->templateInstaller->install($request)
        );
    }
}

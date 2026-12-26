<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Controller\Adminhtml\Secret;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Exception\LocalizedException;
use MageOS\Workflows\Model\Secrets\SecretKeyValidator;
use MageOS\Workflows\Model\Variable\SecretsProviderInterface;
use MageOS\WorkflowsAdminUi\Controller\Adminhtml\AbstractJsonAction;
use Psr\Log\LoggerInterface;

/**
 * Stores a new password or key for use in workflows: POST name, value
 *   => {"name": "erp_token"}. The value is encrypted and never sent back.
 */
class Save extends AbstractJsonAction implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::secrets';

    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        private readonly SecretsProviderInterface $secretsProvider,
        private readonly SecretKeyValidator $keyValidator
    ) {
        parent::__construct($context, $logger);
    }

    /**
     * @inheritDoc
     */
    protected function respond(): array
    {
        $name = trim((string) $this->getStringParam('name'));
        $value = (string) $this->getStringParam('value');
        if (!$this->keyValidator->isValid($name) || strlen($name) > 128) {
            throw new LocalizedException(__('Use only letters, numbers, "_" and "-" for the name.'));
        }
        if (trim($value) === '') {
            throw new LocalizedException(__('Enter the password or key.'));
        }
        // Other workflows may use it, so an existing one is never replaced by accident
        if (in_array(mb_strtolower($name), array_map('mb_strtolower', $this->secretsProvider->listKeys()), true)) {
            throw new LocalizedException(__('There is already one with this name. Choose another name.'));
        }
        $this->secretsProvider->set($name, $value);

        return ['name' => $name];
    }
}

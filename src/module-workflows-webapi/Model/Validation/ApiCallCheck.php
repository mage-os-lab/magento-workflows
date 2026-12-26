<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsWebapi\Model\Validation;

use Magento\Framework\AuthorizationInterface;
use MageOS\Workflows\Model\Definition\Definition;
use MageOS\Workflows\Model\Validation\Check\CheckInterface;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use MageOS\Workflows\Model\Validation\ValidationSubject;
use MageOS\WorkflowsWebapi\Action\Api\CallApi;
use MageOS\WorkflowsWebapi\Model\Integrations;
use MageOS\WorkflowsWebapi\Model\Routes;

/**
 * Checks API calls when a workflow is saved. Nobody can use an integration to
 * do what they may not do themselves.
 */
class ApiCallCheck implements CheckInterface
{
    public const CODE_ROUTE_UNKNOWN = 'API_CALL_UNKNOWN';
    public const CODE_NOT_ALLOWED = 'API_CALL_NOT_ALLOWED';
    public const CODE_INTEGRATION = 'API_CALL_INTEGRATION';

    /** Magento asks for these while it saves, no route names them */
    private const UNNAMED_PERMISSIONS = [
        'Magento\\Customer\\Api\\AccountManagementInterface' => 'Magento_Customer::manage', // customer group
        'Magento\\Catalog\\Api\\ProductRepositoryInterface' => 'Magento_Catalog::edit_product_design',
        'Magento\\Catalog\\Api\\CategoryRepositoryInterface' => 'Magento_Catalog::edit_category_design',
        'Magento\\Cms\\Api\\PageRepositoryInterface' => 'Magento_Cms::save_design',
    ];

    public function __construct(
        private readonly Routes $routes,
        private readonly Integrations $integrations,
        private readonly AuthorizationInterface $authorization
    ) {
    }

    /**
     * @inheritDoc
     */
    public function check(ValidationSubject $subject, ValidationContext $context): array
    {
        $messages = [];
        foreach ($subject->getDefinition()?->getSteps() ?? [] as $stepKey => $step) {
            if (($step['type'] ?? null) !== Definition::STEP_ACTION || ($step['action'] ?? null) !== CallApi::CODE) {
                continue;
            }
            $config = is_array($step['config'] ?? null) ? $step['config'] : [];
            foreach ($this->checkStep($config, $context) as $code => $message) {
                $messages[] = ValidationMessage::error($code, $message, (string)$stepKey);
            }
        }
        return $messages;
    }

    /**
     * @param array<string, mixed> $config
     * @return array<string, string> code => message
     */
    private function checkStep(array $config, ValidationContext $context): array
    {
        $errors = [];
        $name = trim((string)($config['route'] ?? ''));
        $route = $this->routes->get($name);
        if ($route === null && $name !== '') {
            $errors[self::CODE_ROUTE_UNKNOWN] = (string)__('Workflows can\'t use the API call "%1".', $name);
        }
        $integrationId = (int)trim((string)($config['integration_id'] ?? ''));
        if ($route !== null && $context->getAuthMode() !== ValidationContext::MODE_SYSTEM && !$context->isDryRun()) {
            foreach ($route->resources as $resource) {
                if ($resource !== 'anonymous' && !$this->authorization->isAllowed($resource)) {
                    $errors[self::CODE_NOT_ALLOWED] = (string)__(
                        'You need the permission "%1" yourself to use the API call "%2".',
                        $resource,
                        $name
                    );
                }
            }
            $unnamed = self::UNNAMED_PERMISSIONS[$route->serviceClass] ?? null;
            if ($unnamed !== null && $route->sendsData() && $this->integrations->isAllowed($integrationId, [$unnamed])
                && !$this->authorization->isAllowed($unnamed)
            ) {
                $errors[self::CODE_NOT_ALLOWED] = (string)__(
                    'The integration has the permission "%1", but you don\'t. Pick another one.',
                    $unnamed
                );
            }
        }
        if (trim((string)($config['integration_id'] ?? '')) !== '') {
            $error = $this->checkIntegration($integrationId, !empty($config['allow_full_access']));
            if ($error !== null) {
                $errors[self::CODE_INTEGRATION] = $error;
            }
        }
        return $errors;
    }

    private function checkIntegration(int $integrationId, bool $allowFullAccess): ?string
    {
        if ($this->integrations->getActiveName($integrationId) === null) {
            return (string)__('The integration of the API call doesn\'t exist or isn\'t active.');
        }
        if (!$allowFullAccess && $this->integrations->hasFullAccess($integrationId)) {
            return (string)__(
                'This integration may do everything. Pick one with fewer permissions or allow it in the step.'
            );
        }
        return null;
    }
}

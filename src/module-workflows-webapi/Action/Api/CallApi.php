<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsWebapi\Action\Api;

use Magento\Framework\DB\Adapter\ConnectionException;
use Magento\Framework\DB\Adapter\DeadlockException;
use Magento\Framework\DB\Adapter\LockWaitException;
use Magento\Framework\Exception\LocalizedException;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\ConfigFieldTypesInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Model\Action\AbstractAction;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Model\Action\OnceGuard;
use MageOS\Workflows\Model\Action\StoreScope;
use MageOS\WorkflowsWebapi\Model\ApiCaller;
use MageOS\WorkflowsWebapi\Model\Integrations;
use MageOS\WorkflowsWebapi\Model\OwnerAccess;
use MageOS\WorkflowsWebapi\Model\Route;
use MageOS\WorkflowsWebapi\Model\Routes;
use Psr\Log\LoggerInterface;

/**
 * api.call — calls a REST route of this shop with the permissions of an
 * integration. The route is fixed when the workflow is saved, variables only
 * fill in values.
 */
class CallApi extends AbstractAction implements
    SimulateableActionInterface,
    DescribesOutputInterface,
    ConfigFieldTypesInterface
{
    public const CODE = 'api.call';

    private const MAX_ANSWER_BYTES = 262144;

    public function __construct(
        private readonly Routes $routes,
        private readonly Integrations $integrations,
        private readonly ApiCaller $apiCaller,
        private readonly StoreScope $storeScope,
        private readonly OnceGuard $onceGuard,
        private readonly LoggerInterface $logger,
        private readonly OwnerAccess $owner
    ) {
    }

    public function getCode(): string
    {
        return self::CODE;
    }

    public function getLabel(): string
    {
        return (string)__('Call the Mage-OS API');
    }

    public function getDescription(): string
    {
        return (string)__('Reads or changes anything the REST API of this shop offers.');
    }

    public function getGroup(): string
    {
        return (string)__('Advanced');
    }

    public function getConfigForm(): array
    {
        return [
            [
                'name' => 'route',
                'label' => (string)__('API call'),
                'type' => 'select',
                'required' => true,
                'options_search' => ['source' => 'api_routes', 'min_chars' => 0],
                'help' => (string)__('GET reads, POST and PUT save, DELETE deletes.'),
            ],
            [
                'name' => 'params',
                'label' => (string)__('Values for the address'),
                'type' => 'textarea',
                'required' => false,
                'placeholder' => 'id = 42',
                'help' => (string)__(
                    'One per line, for each part of the call that starts with a colon. '
                    . 'Filters go here as well, for example searchCriteria[pageSize] = 10.'
                ),
            ],
            [
                'name' => 'body',
                'label' => (string)__('Data to send (JSON)'),
                'type' => 'textarea',
                'required' => false,
                'placeholder' => '{"statusHistory": {"comment": "Checked"}}',
                'help' => (string)__('For POST and PUT. Variables work inside and outside of quotes.'),
            ],
            [
                'name' => 'integration_id',
                'label' => (string)__('Use the permissions of'),
                'type' => 'select',
                'required' => true,
                'options_search' => ['source' => 'api_integrations', 'min_chars' => 0],
                'help' => (string)__(
                    'Choose an active integration from System > Integrations. It and the workflow owner must both '
                    . 'have permission for this call when it runs.'
                ),
            ],
            [
                'name' => 'allow_full_access',
                'label' => (string)__('Allow an integration with access to everything'),
                'type' => 'boolean',
                'required' => false,
                'help' => (string)__('A mistake in this step could then change anything in your shop.'),
            ],
            $this->storeScope->getField('0'),
        ];
    }

    /**
     * @inheritDoc
     */
    public function getConfigFieldTypes(): array
    {
        return ['params' => self::LINES, 'body' => self::JSON];
    }

    public function getOutputFields(): array
    {
        return [
            'response' => (string)__('Answer of the API'),
        ];
    }

    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        return $this->run($ctx, $config, false);
    }

    public function simulate(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        return $this->run($ctx, $config, true);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function run(ExecutionContextInterface $ctx, array $config, bool $simulate): ActionResultInterface
    {
        foreach (['route', 'integration_id'] as $key) {
            if ($this->stringConfig($config, $key) === null) {
                return $this->missingConfig($key);
            }
        }
        try {
            $route = $this->getRoute((string)$this->stringConfig($config, 'route'));
            $integrationId = (int)$this->stringConfig($config, 'integration_id');
            $integration = $this->checkPermissions(
                $route,
                $integrationId,
                $this->boolConfig($config, 'allow_full_access')
            );
            $values = $this->parseValues($route, $this->stringConfig($config, 'params') ?? '');
            $data = $this->parseData($route, $this->stringConfig($config, 'body') ?? '');
            $storeId = $this->storeScope->resolve($config, $ctx, '0');
        } catch (LocalizedException $e) {
            return ActionResult::failure($e->getMessage());
        }
        if ($simulate) {
            return $this->simulated(
                (string)__(
                    'Call %1 %2 as "%3"',
                    $route->method,
                    $route->getAddress($values),
                    $integration
                ),
                ['response' => []]
            );
        }

        try {
            $roleId = $this->owner->check($ctx->getExecution()->getWorkflowId(), $route);
        } catch (LocalizedException $e) {
            return ActionResult::failure($e->getMessage());
        }

        // A call that saves something must not run again when the queue delivers the step twice
        $isGuarded = $route->method !== 'GET';
        if ($isGuarded && !$this->onceGuard->claim($ctx, $this->stepKey($ctx))) {
            return ActionResult::skipped((string)__('This call was already made.'));
        }
        try {
            $answer = $this->owner->run(
                $roleId,
                fn () => $this->apiCaller->call($route, $integrationId, $values, $data, $storeId)
            );
        } catch (\Throwable $e) {
            $result = $this->toFailure($e);
            if ($isGuarded && $result->isRetryable()) {
                $this->onceGuard->release($ctx, $this->stepKey($ctx));
            }
            return $result;
        }
        return $this->toResult($route, $answer);
    }

    /**
     * @throws LocalizedException
     */
    private function getRoute(string $name): Route
    {
        return $this->routes->get($name)
            ?? throw new LocalizedException(__('Workflows can\'t use the API call "%1".', $name));
    }

    /**
     * @throws LocalizedException
     */
    private function checkPermissions(Route $route, int $integrationId, bool $allowFullAccess): string
    {
        $this->integrations->refresh();
        $name = $this->integrations->getActiveName($integrationId);
        if ($name === null) {
            throw new LocalizedException(__('The integration doesn\'t exist or isn\'t active.'));
        }
        if (!$allowFullAccess && $this->integrations->hasFullAccess($integrationId)) {
            throw new LocalizedException(
                __('The integration "%1" may do everything. Pick another one or allow it in the step.', $name)
            );
        }
        if (!$this->integrations->isAllowed($integrationId, $route->resources)) {
            throw new LocalizedException(__(
                'The integration "%1" may not make this call. It needs the permission %2.',
                $name,
                implode(', ', $route->resources)
            ));
        }
        return $name;
    }

    /**
     * @return array<string, mixed>
     * @throws LocalizedException
     */
    private function parseValues(Route $route, string $text): array
    {
        $pairs = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }
            [$name, $value] = array_map('trim', explode('=', $line, 2)) + [1 => null];
            $name = ltrim($name, ':');
            if ($value === null || $name === '') {
                throw new LocalizedException(__('Write "name = value" instead of "%1".', trim($line)));
            }
            if (isset($pairs[$name])) {
                throw new LocalizedException(__('"%1" has two values.', $name));
            }
            $pairs[$name] = str_replace(['%5B', '%5D'], ['[', ']'], rawurlencode($name)) . '=' . rawurlencode($value);
        }
        // phpcs:ignore Magento2.Functions.DiscouragedFunction
        parse_str(implode('&', $pairs), $values);
        foreach ($route->getPlaceholders() as $name) {
            if (!is_string($values[$name] ?? null) || $values[$name] === '') {
                throw new LocalizedException(__('Add a value for "%1", or check the one you inserted there.', $name));
            }
        }
        return $values;
    }

    /**
     * @return array<string, mixed>
     * @throws LocalizedException
     */
    private function parseData(Route $route, string $json): array
    {
        if ($json === '') {
            return [];
        }
        if (!$route->sendsData()) {
            throw new LocalizedException(__('A %1 call can\'t send data. Empty that field.', $route->method));
        }
        $data = json_decode($json, true);
        if (!is_array($data)) {
            throw new LocalizedException(__('The data to send is not valid JSON: %1.', json_last_error_msg()));
        }
        return $data;
    }

    private function toFailure(\Throwable $e): ActionResult
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof DeadlockException
                || $cause instanceof LockWaitException
                || $cause instanceof ConnectionException
            ) {
                return ActionResult::failure((string)__('The database is busy.'), true);
            }
        }
        if ($e instanceof LocalizedException) {
            return ActionResult::failure($e->getMessage());
        }
        // The same as in the REST API: internal errors can contain anything
        $this->logger->critical($e);
        return ActionResult::failure((string)__('The API call failed with an internal error. See exception.log.'));
    }

    private function toResult(Route $route, mixed $answer): ActionResult
    {
        $size = strlen((string)json_encode($answer));
        if ($size <= self::MAX_ANSWER_BYTES) {
            return ActionResult::success(['response' => $answer]);
        }
        if ($route->method === 'GET') {
            return ActionResult::failure(
                (string)__('The answer is too long (%1 KB). Ask for fewer entries.', (int)($size / 1024))
            );
        }
        return ActionResult::success(['response' => null, 'truncated' => true]);
    }
}

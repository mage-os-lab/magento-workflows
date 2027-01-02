<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsUrlRewrite\Action\Redirect;

use Magento\Framework\Exception\LocalizedException;
use Magento\Store\Model\StoreManagerInterface;
use MageOS\Workflows\Api\ActionResultInterface;
use MageOS\Workflows\Api\DescribesOutputInterface;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\SimulateableActionInterface;
use MageOS\Workflows\Model\Action\AbstractAction;
use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Model\Action\StoreScope;
use MageOS\WorkflowsUrlRewrite\Model\RedirectAddress;
use MageOS\WorkflowsUrlRewrite\Model\Redirects;

/**
 * redirect.create — sends visitors of an old address to a new one. Never hides
 * a page that exists.
 */
class CreateRedirect extends AbstractAction implements SimulateableActionInterface, DescribesOutputInterface
{
    public function __construct(
        private readonly Redirects $redirects,
        private readonly RedirectAddress $address,
        private readonly StoreScope $storeScope,
        private readonly StoreManagerInterface $storeManager
    ) {
    }

    public function getCode(): string
    {
        return 'redirect.create';
    }

    public function getLabel(): string
    {
        return (string)__('Create URL Redirect');
    }

    public function getDescription(): string
    {
        return (string)__('Sends visitors of an old address to a new one.');
    }

    public function getGroup(): string
    {
        return (string)__('Content');
    }

    public function getConfigForm(): array
    {
        return [
            [
                'name' => 'from',
                'label' => (string)__('Old address'),
                'type' => 'text',
                'required' => true,
                'placeholder' => 'old-jacket.html',
                'help' => (string)__(
                    'The part after your domain. "Delete Product" gives you the former address of the product.'
                ),
            ],
            [
                'name' => 'to',
                'label' => (string)__('New address'),
                'type' => 'text',
                'required' => true,
                'placeholder' => 'men/jackets.html',
                'help' => (string)__('The part after your domain, or a full address with https://.'),
            ],
            [
                'name' => 'type',
                'label' => (string)__('How long'),
                'type' => 'select',
                'required' => false,
                'default' => (string)Redirects::PERMANENT,
                'options' => [
                    ['value' => (string)Redirects::PERMANENT, 'label' => (string)__('For good (301)')],
                    ['value' => (string)Redirects::TEMPORARY, 'label' => (string)__('For now (302)')],
                ],
                'help' => (string)__('Search engines move to the new address only with "For good".'),
            ],
            $this->storeScope->getField('0'),
            [
                'name' => 'replace',
                'label' => (string)__('Replace an existing redirect'),
                'type' => 'boolean',
                'required' => false,
                'help' => (string)__('If the old address already leads somewhere else. Otherwise it stays as it is.'),
            ],
        ];
    }

    public function getOutputFields(): array
    {
        return [
            'from' => (string)__('Old address'),
            'to' => (string)__('New address'),
            'saved' => (string)__('Number of store views it was saved for'),
        ];
    }

    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        try {
            return $this->redirects->transaction(fn () => $this->run($ctx, $config, false));
        } catch (\Exception $e) {
            return $this->saveFailed((string)__('The redirect could not be saved: %1', $e->getMessage()), $e);
        }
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
        foreach (['from', 'to'] as $key) {
            if ($this->stringConfig($config, $key) === null) {
                return $this->missingConfig($key);
            }
        }
        $type = $this->intConfig($config, 'type', Redirects::PERMANENT);
        if (!in_array($type, [Redirects::PERMANENT, Redirects::TEMPORARY], true)) {
            return ActionResult::failure((string)__('A redirect is either 301 or 302.'));
        }
        try {
            $from = $this->address->from((string)$this->stringConfig($config, 'from'));
            $to = $this->address->to((string)$this->stringConfig($config, 'to'));
            // Every store view is checked before the first one is saved
            $pending = $this->getPending($config, $ctx, $from, $to, $type);
        } catch (LocalizedException $e) {
            return ActionResult::failure($e->getMessage());
        }
        if ($pending === []) {
            return ActionResult::skipped((string)__('"%1" already has a redirect.', $from));
        }

        $output = ['from' => $from, 'to' => $to, 'saved' => count($pending)];
        if ($simulate) {
            return $this->simulated((string)__('Redirect "%1" to "%2" (%3)', $from, $to, $type), $output);
        }
        $description = (string)__('Workflow: %1', $ctx->getWorkflow()['name'] ?? '');
        foreach ($pending as $storeId => $existing) {
            $this->redirects->save($from, $to, $type, $storeId, $description, $existing);
        }
        return ActionResult::success($output);
    }

    /**
     * @param array<string, mixed> $config
     * @return array<int, \Magento\UrlRewrite\Service\V1\Data\UrlRewrite|null> store ID => redirect to replace
     * @throws LocalizedException
     */
    private function getPending(
        array $config,
        ExecutionContextInterface $ctx,
        string $from,
        string $to,
        int $type
    ): array {
        $storeId = $this->storeScope->resolve($config, $ctx, '0');
        // Magento looks redirects up per store view, there is none for all of them
        $storeIds = $storeId > 0 ? [$storeId] : array_map('intval', array_keys($this->storeManager->getStores()));
        $pending = [];
        foreach ($storeIds as $id) {
            $existing = $this->redirects->findFrom($from, $id);
            if ($existing !== null) {
                $isSame = $existing->getTargetPath() === $to && (int)$existing->getRedirectType() === $type;
                if ($isSame || !$this->boolConfig($config, 'replace')) {
                    continue;
                }
            }
            if ($this->redirects->isLoop($from, $to, $id)) {
                throw new LocalizedException(__('"%1" leads back to "%2".', $to, $from));
            }
            $pending[$id] = $existing;
        }
        return $pending;
    }
}

<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsUrlRewrite\Action\Redirect;

use Magento\Framework\Exception\LocalizedException;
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
 * redirect.delete — deletes the redirect of an old address or all that lead to a new one.
 */
class DeleteRedirects extends AbstractAction implements SimulateableActionInterface, DescribesOutputInterface
{
    private const BY_OLD = 'old';
    private const BY_NEW = 'new';

    public function __construct(
        private readonly Redirects $redirects,
        private readonly RedirectAddress $address,
        private readonly StoreScope $storeScope
    ) {
    }

    public function getCode(): string
    {
        return 'redirect.delete';
    }

    public function getLabel(): string
    {
        return (string)__('Delete URL Redirects');
    }

    public function getDescription(): string
    {
        return (string)__('Deletes the redirects from or to an address. Pages stay as they are.');
    }

    public function getGroup(): string
    {
        return (string)__('Content');
    }

    public function getConfigForm(): array
    {
        return [
            [
                'name' => 'by',
                'label' => (string)__('Which redirects'),
                'type' => 'select',
                'required' => false,
                'default' => self::BY_OLD,
                'options' => [
                    ['value' => self::BY_OLD, 'label' => (string)__('The one that starts at this address')],
                    ['value' => self::BY_NEW, 'label' => (string)__('All that lead to this address')],
                ],
            ],
            [
                'name' => 'address',
                'label' => (string)__('Address'),
                'type' => 'text',
                'required' => true,
                'placeholder' => 'old-jacket.html',
                'help' => (string)__('The part after your domain, or a full address with https://.'),
            ],
            $this->storeScope->getField('0'),
            [
                'name' => 'confirm',
                'label' => (string)__('Yes, delete these redirects'),
                'type' => 'boolean',
                'required' => true,
                'help' => (string)__('Visitors with the old address then see "page not found".'),
            ],
        ];
    }

    public function getOutputFields(): array
    {
        return [
            'deleted' => (string)__('Number of deleted redirects'),
        ];
    }

    public function execute(ExecutionContextInterface $ctx, array $config): ActionResultInterface
    {
        try {
            return $this->redirects->transaction(fn () => $this->run($ctx, $config, false));
        } catch (\Exception $e) {
            return $this->saveFailed((string)__('The redirects could not be deleted: %1', $e->getMessage()), $e);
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
        if (!$this->boolConfig($config, 'confirm')) {
            return ActionResult::failure((string)__('Confirm in the step that the redirects may be deleted.'));
        }
        $address = $this->stringConfig($config, 'address');
        if ($address === null) {
            return $this->missingConfig('address');
        }
        try {
            $byNew = $this->stringConfig($config, 'by') === self::BY_NEW;
            $redirects = $this->redirects->find(
                $byNew ? null : $this->address->from($address),
                $byNew ? $this->address->to($address) : null,
                $this->storeScope->resolve($config, $ctx, '0')
            );
        } catch (LocalizedException $e) {
            return ActionResult::failure($e->getMessage());
        }
        if ($redirects === []) {
            return ActionResult::skipped((string)__('There is no such redirect.'));
        }
        $output = ['deleted' => count($redirects)];
        if ($simulate) {
            return $this->simulated((string)(count($redirects) === 1
                ? __('Delete 1 redirect')
                : __('Delete %1 redirects', count($redirects))), $output);
        }
        $this->redirects->delete($redirects);
        return ActionResult::success($output);
    }
}

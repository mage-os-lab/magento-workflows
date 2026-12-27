<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsCatalog\Action\Data;

use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\Authorization\RoleLocatorInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Module\Manager;
use MageOS\Workflows\Api\ExecutionContextInterface;
use MageOS\Workflows\Api\NeedsSetupInterface;
use MageOS\Workflows\Model\Action\GroupedReport;
use MageOS\Workflows\Model\Report\CalendarGroup;
use MageOS\Workflows\Model\Report\Period;
use MageOS\Workflows\Model\Report\ReportQuery;
use MageOS\Workflows\Model\Search\RecordSearch;
use MageOS\Workflows\Model\Search\SearchException;
use MageOS\WorkflowsCatalog\Model\Report\ProductVisitsQuery;

/**
 * Visits inferred from the product views already recorded by Magento Reports.
 * This action never enables collection or exposes a visitor, session or customer ID.
 */
class ProductVisits extends GroupedReport implements NeedsSetupInterface
{
    private const PERMISSION = 'Magento_Reports::viewed';

    public function __construct(
        private readonly RecordSearch $search,
        private readonly ProductVisitsQuery $query,
        private readonly ScopeConfigInterface $config,
        private readonly Manager $modules,
        private readonly AuthorizationInterface $authorization,
        private readonly RoleLocatorInterface $roles
    ) {
    }

    public function getCode(): string
    {
        return 'data.product_visits';
    }

    public function getLabel(): string
    {
        return (string) __('Group Product Visits');
    }

    public function getDescription(): string
    {
        return (string) __('See how often shoppers viewed products, using the product views recorded by Magento Reports.');
    }

    public function getAclResource(): ?string
    {
        return self::PERMISSION;
    }

    protected function mayRead(): bool
    {
        return !$this->roles->getAclRoleId() || $this->authorization->isAllowed(self::PERMISSION);
    }

    protected function queryLanguage(): ReportQuery
    {
        return new ReportQuery(['product_visits'], $this->groups(), $this->metrics());
    }

    public function getConfigFieldTypes(): array
    {
        return ['query' => self::LITERAL];
    }

    public function getConfigForm(): array
    {
        return [
            ...$this->reportFields(Period::fields()),
            ['name' => 'audience', 'label' => (string) __('Include'), 'type' => 'select', 'default' => 'all',
                'options' => [
                    ['value' => 'all', 'label' => (string) __('All recorded visitors')],
                    ['value' => 'guest', 'label' => (string) __('Guests')],
                    ['value' => 'customer', 'label' => (string) __('Signed-in customers')],
                ],
                'required' => true,
                'help' => (string) __(
                    'A visit starts with a recorded product view after 30 minutes without one in that store view. '
                    . 'Visits without product views do not appear.'
                )],
        ];
    }

    public function getOutputFields(): array
    {
        return parent::getOutputFields() + ['from' => (string) __('First Day'), 'to' => (string) __('Last Day')];
    }

    protected function groups(): array
    {
        return [
            ...CalendarGroup::labels(),
            'store' => (string) __('Store View'),
            'audience' => (string) __('Visitor Type'),
        ];
    }

    protected function metrics(): array
    {
        return [
            'visits' => (string) __('Product visits started'),
            'views' => (string) __('Product views'),
            'visitors' => (string) __('Distinct visitors'),
            'viewed_products' => (string) __('Distinct products viewed'),
            'guest_visits' => (string) __('Guest visits started'),
            'customer_visits' => (string) __('Customer visits started'),
        ];
    }

    public function findConfigProblems(array $config): array
    {
        $errors = parent::findConfigProblems($config) + ($this->usesQuery($config) ? [] : Period::problems($config));
        if (!in_array($config['audience'] ?? 'all', ['all', 'guest', 'customer'], true)) {
            $errors['audience'] = (string) __('Choose which visitors to include.');
        }
        if (!empty($config['conditions'])) {
            $errors['audience'] = (string) __('Use the visitor type and period to filter product visits.');
        }
        $missing = $this->getMissingSetup();
        if ($missing !== null) {
            $errors['setup'] = $missing['text'];
        }
        return $errors;
    }

    public function getMissingSetup(): ?array
    {
        $installed = $this->modules->isEnabled('Magento_Reports');
        if ($installed && $this->config->isSetFlag('reports/options/enabled')
            && $this->config->isSetFlag('reports/options/product_view_enabled')
        ) {
            return null;
        }
        return [
            'text' => (string) __('Product view reporting is off. This step needs recorded product views.'),
            'path' => $installed ? 'adminhtml/system_config/edit/section/reports/from_workflows/1' : '',
            'resource' => 'Magento_Reports::reports',
        ];
    }

    protected function report(ExecutionContextInterface $ctx, array $config): array
    {
        $websites = $this->search->websitesFor($ctx);
        $zone = $this->search->getTimezone($websites);
        return $this->selectColumns($config, $zone, function (array $settings) use ($websites, $zone): array {
            $problems = Period::problems($settings, false);
            if ($problems !== []) {
                throw new SearchException(reset($problems));
            }
            return $this->query->read($settings, $this->metrics(), $websites, $zone);
        });
    }
}

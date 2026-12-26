<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Block\Adminhtml;

use Magento\Backend\Block\Widget\Container;
use Magento\Backend\Block\Widget\Context;
use Magento\Framework\Locale\ResolverInterface;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\Framework\Phrase;
use Magento\Store\Model\Store;
use MageOS\Workflows\Cron\PruneExecutions;
use MageOS\Workflows\Model\Engine\CircuitBreaker;
use MageOS\Workflows\Model\Queue\RetryLater;
use MageOS\Workflows\Model\Template\CompatibilityChecker;
use MageOS\Workflows\Model\Template\TemplateSourceInterface;
use MageOS\WorkflowsAdminUi\Model\AiSetup;
use MageOS\WorkflowsAdminUi\Model\EditorUrl;

/**
 * The questions people have about workflows, with the numbers of this shop
 */
class Help extends Container
{
    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly CircuitBreaker $circuitBreaker,
        private readonly ModuleManager $moduleManager,
        private readonly AiSetup $aiSetup,
        private readonly TemplateSourceInterface $templates,
        private readonly CompatibilityChecker $compatibility,
        private readonly ResolverInterface $locale,
        private readonly EditorUrl $editor,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    /**
     * @return array<int, array{id: string, title: Phrase, items: array<int, array{
     *     question: Phrase, answer: Phrase, link?: array{label: Phrase, url: string}|null, prompt?: Phrase
     * }>}>
     */
    public function getTopics(): array
    {
        $gallery = $this->getTemplatesUrl();
        return [
            ['id' => 'start', 'title' => __('Getting started'), 'items' => array_filter([
                [
                    'question' => __('What starts a workflow?'),
                    'answer' => __(
                        'An event like a new order, a schedule like every Monday at 9, or a manual start. '
                        . 'Each start creates a run. Open the run to see which conditions matched and what happened.'
                    ),
                ],
                [
                    'question' => __('Can I test a workflow without changing my shop?'),
                    'answer' => __(
                        'Yes. Choose “Test” and pick an order, customer or product. You can see which steps would '
                        . 'run without changing the record or sending any messages.'
                    ),
                ],
                [
                    'question' => __('How is “Run now” different from “Test”?'),
                    'answer' => __('“Run now” makes real changes and sends messages. Use “Test” first to check the result.'),
                ],
                $gallery === null ? null : [
                    'question' => __('Where can I find more examples?'),
                    'answer' => __(
                        'Browse templates by goal, then choose one to see its steps. '
                        . 'You can change the details and test the workflow before turning it on.'
                    ),
                    'link' => ['label' => __('Start from a template'), 'url' => $gallery],
                ],
                !$this->aiSetup->isReady() && !$this->aiSetup->isMissing() ? null : [
                    'question' => __('Can I just describe what I need?'),
                    'answer' => $this->aiSetup->isReady()
                        ? __(
                            'Yes. Choose "Create workflow" and write what should happen, in your own words. '
                            . 'Check the result before you turn it on.'
                        )
                        : __(
                            'Yes, as soon as an AI provider is set up. Then you can write what should happen, '
                            . 'in your own words, after "Create workflow".'
                        ),
                    'link' => $this->aiSetup->getUrl() === ''
                        ? null
                        : ['label' => __('Set up an AI provider'), 'url' => $this->aiSetup->getUrl()],
                ],
                [
                    'question' => __('How quickly do workflows run?'),
                    'answer' => __(
                        'Workflows run in the background. A step after a wait can start a minute late.'
                    ),
                ],
            ])],
            ['id' => 'manage', 'title' => __('Managing workflows'), 'items' => [
                [
                    'question' => __('Do my changes affect runs already in progress?'),
                    'answer' => __(
                        'They finish with the version they started with. New runs use your changes. So do failed runs '
                        . 'that you try again.'
                    ),
                ],
                [
                    'question' => __('What happens when I turn a workflow off?'),
                    'answer' => __('Nothing new starts. Runs that are going on finish, unless you cancel them.'),
                ],
                [
                    'question' => __('How do I see who changed a workflow?'),
                    'answer' => __(
                        'Open the workflow and choose "Version history" in its menu. There you can also go back to '
                        . 'an earlier version.'
                    ),
                ],
            ]],
            ['id' => 'fix', 'title' => __('Troubleshooting'), 'items' => [
                [
                    'question' => __('Why did a workflow skip an order?'),
                    'answer' => __(
                        'Open the order and choose “Workflow runs” to see which condition didn’t match. '
                        . 'An order placed before the workflow was turned on won’t start it.'
                    ),
                ],
                [
                    'question' => __('What happens when a step fails?'),
                    'answer' => __(
                        'If it can work later, for example because another system doesn\'t answer, it is tried again '
                        . 'after %1, %2 and %3 minutes. If it still fails, the run stops there. After %4 failed runs '
                        . 'in a row, the workflow is turned off.',
                        ...[...RetryLater::WAIT_MINUTES, $this->circuitBreaker->getThreshold()]
                    ),
                ],
                [
                    'question' => __('Who gets notified when a run fails?'),
                    'answer' => __(
                        'There is a message behind the bell at the top of the page, for the first failed run of a '
                        . 'workflow and then once a week as long as it lasts. If you enter an address, you also get '
                        . 'an email.'
                    ),
                    'link' => $this->getSettingsLink(__('Choose who gets an email')),
                ],
                [
                    'question' => __('How do I retry a failed run?'),
                    'answer' => __(
                        'Open the failed run. It says which step failed and why. Fix the cause, then choose '
                        . '"Try again now". Steps that worked aren\'t repeated.'
                    ),
                    'link' => $this->getLink(__('Show failed runs'), 'MageOS_Workflows::view', $this->getUrl(
                        'mageos_workflows/execution/index',
                        ['_query' => ['filters' => ['status' => ['failed', 'retrying']]]]
                    )),
                ],
                [
                    'question' => __('How do I stop everything at once?'),
                    'answer' => __(
                        'Choose "Pause all" above the list of workflows. None starts until somebody starts them again, '
                        . 'or until the day you choose.'
                    ),
                    'link' => $this->getLink(
                        __('Show the workflows'),
                        'MageOS_Workflows::view',
                        $this->getUrl('mageos_workflows/workflow/index')
                    ),
                ],
            ]],
            ['id' => 'more', 'title' => __('More questions'), 'items' => array_filter([
                [
                    'question' => __('Do customers get an email when a workflow changes their order?'),
                    'answer' => __(
                        'Only if you want it. "Cancel Order" or "Hold Order" send nothing by themselves. Add the step '
                        . '"Send Email" if the customer should know.'
                    ),
                ],
                !$this->moduleManager->isEnabled('MageOS_WorkflowsApprovals') ? null : [
                    'question' => __('Who may decide when a workflow asks for approval?'),
                    'answer' => __(
                        'Everyone with the permission "Approve and Reject". If the step names a person or a role, '
                        . 'only they can.'
                    ),
                    'link' => $this->getLink(
                        __('Show the roles'),
                        'Magento_User::acl_roles',
                        $this->getUrl('adminhtml/user_role')
                    ),
                ],
                !$this->moduleManager->isEnabled('MageOS_WorkflowsApprovals') ? null : [
                    'question' => __('What does a colleague need who only decides?'),
                    'answer' => __(
                        'A role with "View Approvals" and "Approve and Reject", under Marketing > Workflows. With '
                        . '"View Workflows and Runs" they also see how a workflow works. The message behind the bell '
                        . 'needs "Show Toolbar", under System > Other Settings > Notifications.'
                    ),
                ],
                !$this->moduleManager->isEnabled('MageOS_WorkflowsApprovals') ? null : [
                    'question' => __('What if nobody decides in time?'),
                    'answer' => __(
                        'The run goes on with the path "Time is up". If there is no step on it, the run ends and '
                        . 'everything stays as it is.'
                    ),
                ],
                [
                    'question' => __('How long can I look at runs?'),
                    'answer' => __(
                        'They are deleted after %1 days.',
                        (int) $this->_scopeConfig->getValue(PruneExecutions::CONFIG_RETENTION_DAYS)
                            ?: PruneExecutions::DEFAULT_RETENTION_DAYS
                    ),
                    'link' => $this->getSettingsLink(__('Change this')),
                ],
            ])],
        ];
    }

    /**
     * @return string|null
     */
    public function getTemplatesUrl(): ?string
    {
        return $this->_authorization->isAllowed('MageOS_Workflows::manage')
            ? $this->getUrl('mageos_workflows/template/index')
            : null;
    }

    /**
     * Open the matching template only when this shop can use it. Older collections have different examples.
     */
    public function getExampleUrl(): ?string
    {
        if (!$this->_authorization->isAllowed('MageOS_Workflows::manage')) {
            return null;
        }
        foreach ($this->templates->list() as $summary) {
            if ($summary->getCode() === 'hold-large-orders'
                && $this->compatibility->check($summary, (string) $this->locale->getLocale())->isCompatible()
            ) {
                return $this->editor->getTemplate($summary->getCode());
            }
        }
        return null;
    }

    /** Show the example in the default store's currency, without looking up an order. */
    public function formatExampleAmount(int $amount): string
    {
        $store = $this->_storeManager->getDefaultStoreView();
        return $store instanceof Store
            ? $store->getCurrentCurrency()->formatTxt($amount, ['precision' => 0])
            : (string) $amount;
    }

    /**
     * @return array{label: Phrase, url: string}|null
     */
    private function getSettingsLink(Phrase $label): ?array
    {
        return $this->_authorization->isAllowed('MageOS_Workflows::manage')
            ? $this->getLink($label, 'Magento_Config::config', $this->getUrl(
                'adminhtml/system_config/edit',
                ['section' => 'mageos_workflows']
            ))
            : null;
    }

    /**
     * @return array{label: Phrase, url: string}|null
     */
    private function getLink(Phrase $label, string $permission, string $url): ?array
    {
        return $this->_authorization->isAllowed($permission) ? ['label' => $label, 'url' => $url] : null;
    }
}

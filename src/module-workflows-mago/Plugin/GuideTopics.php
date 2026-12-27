<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsMago\Plugin;

use Magento\Framework\AuthorizationInterface;
use MageOS\WorkflowsAdminUi\Block\Adminhtml\Help;
use MageOS\WorkflowsAdminUi\Model\AiSetup;
use MageOS\WorkflowsMago\Model\Workflows;
use MageOS\WorkflowsMago\ViewModel\Guide;
use MagoAssistant\Mago\Api\Config\RepositoryInterface;

/**
 * Add searchable, role-specific help only when the assistant integration is installed.
 */
class GuideTopics
{
    /**
     * @param Guide $guide
     * @param AuthorizationInterface $authorization
     * @param RepositoryInterface $config
     * @param AiSetup $aiSetup
     */
    public function __construct(
        private readonly Guide $guide,
        private readonly AuthorizationInterface $authorization,
        private readonly RepositoryInterface $config,
        private readonly AiSetup $aiSetup
    ) {
    }

    /**
     * @param Help $subject
     * @param array<int, array<string, mixed>> $topics
     * @return array<int, array<string, mixed>>
     */
    public function afterGetTopics(Help $subject, array $topics): array
    {
        if (!$this->guide->hasAccess()) {
            return $topics;
        }
        $name = $this->guide->getRunAssistantName();
        if ($name !== null) {
            $title = __('Ask %1', $name);
            $items = $this->examples($name);
        } else {
            $items = $this->setup($subject);
            if (!$items) {
                return $topics;
            }
            $title = __('Set up %1', $this->config->getAssistantName());
        }
        $topics[] = ['id' => 'assistant', 'title' => $title, 'items' => $items];

        return $topics;
    }

    /**
     * @param string $name
     * @return array<int, array<string, mixed>>
     */
    private function examples(string $name): array
    {
        $items = [];
        if ($this->guide->getAssistantName() !== null) {
            $items[] = [
                'question' => __('Can %1 build a workflow for me?', $name),
                'answer' => __(
                    'Try the example below. You can edit the question before sending it. Open the proposed draft, '
                    . 'choose a recipient in the editor and test it. Only turn it on when the result looks right.'
                ),
                'prompt' => __(
                    'At 8 am daily, email me orders still awaiting a first shipment after two days. Skip empty lists.'
                ),
            ];
        }
        $items[] = [
            'question' => __('Which workflows are on right now?'),
            'answer' => __(
                'Ask for the active workflows, then choose Explain on one of the results. '
                . 'If you have a draft, check which version is live before changing anything.'
            ),
            'prompt' => __('Show me my active workflows.'),
        ];
        $items[] = [
            'question' => __('How do I find out why a run failed?'),
            'answer' => __(
                'Start with recent failures. Open a run to see its conditions and step results. '
                . 'You can also ask about a single run using its run number.'
            ),
            'prompt' => __('Show me failed workflow runs from the past seven days.'),
        ];
        if ($this->authorization->isAllowed(Workflows::MANAGE)) {
            $items[] = [
                'question' => __('Can I start from a template instead?'),
                'answer' => __(
                    'Describe the job. Pick a template and check its start, conditions and steps in the preview.'
                ),
                'prompt' => __('Find workflow templates that warn me when stock is low.'),
            ];
            $items[] = [
                'question' => __('What can I automate in this shop?'),
                'answer' => __(
                    'Ask which events can start a workflow or which steps you can add. Try inventory, orders or '
                    . 'a service such as Slack. A connection can be set up and still need a test.'
                ),
                'prompt' => __('Which inventory triggers can I use in Workflows in this shop?'),
            ];
        }
        $items[] = [
            'question' => __('What should I leave out of chat?'),
            'answer' => __(
                'Your question goes to the AI service your shop uses. Describe the rule in general terms. '
                . 'Leave out names, email addresses, passwords and API keys. For a specific run, use its run number.'
            ),
        ];

        return $items;
    }

    /**
     * Only people who can change the corresponding settings get links to setup.
     *
     * @param Help $subject
     * @return array<int, array<string, mixed>>
     */
    private function setup(Help $subject): array
    {
        if (!$this->authorization->isAllowed(Workflows::MANAGE)) {
            return [];
        }
        $items = [];
        if ($this->aiSetup->getUrl() !== '') {
            $items[] = [
                'question' => __('How do I connect an AI service?'),
                'answer' => __(
                    'Under Services, add a provider, choose a model and use Test Connection. '
                    . 'If a package is missing, ask your developer to install the package named in the message. '
                    . 'Save after the test succeeds. You can keep using templates without a connection.'
                ),
                'link' => ['label' => __('Open AI configuration'), 'url' => $this->aiSetup->getUrl()],
            ];
        }
        if ($this->authorization->isAllowed('MagoAssistant_Mago::config')) {
            $items[] = [
                'question' => __('How do I switch on %1?', $this->config->getAssistantName()),
                'answer' => __(
                    'Enable the assistant under General. Under API Settings, choose a working service or use '
                    . 'Automatic if the shop has only one. Save, then reopen this guide to try the examples.'
                ),
                'link' => [
                    'label' => __('Open assistant settings'),
                    'url' => $subject->getUrl('adminhtml/system_config/edit', [
                        'section' => 'mago',
                        'from_workflows' => '1',
                    ]),
                ],
            ];
        }

        return $items;
    }
}

<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminExtension\Block\Adminhtml;

use Magento\Backend\Block\Template;
use Magento\Backend\Block\Template\Context;
use MageOS\Workflows\Model\Suppression\PauseSwitch;
use MageOS\WorkflowsAdminExtension\Model\MissedOrders;

/**
 * Above the workflows, for some days after a pause: how many orders came in meanwhile, and how to
 * run a workflow for them
 */
class AfterPause extends Template
{
    private const SHOWN_SECONDS = 3 * 86400;

    /** @var array{from: string, to: string|null, by: string|null}|null */
    private ?array $pause = null;

    private int $count = 0;

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        Context $context,
        private readonly PauseSwitch $pauseSwitch,
        private readonly MissedOrders $missedOrders,
        array $data = []
    ) {
        parent::__construct($context, $data);
    }

    public function getMessage(): string
    {
        $time = $this->pauseSwitch->formatTime((string) $this->pause['to']);

        return (string) ($this->count === 1
            ? __('The workflows are running again since %1. 1 order came in while they were paused.', $time)
            : __(
                'The workflows are running again since %1. %2 orders came in while they were paused.',
                $time,
                $this->count
            ));
    }

    public function getLinkLabel(): string
    {
        return (string) ($this->count === 1 ? __('Show it') : __('Show them'));
    }

    public function getOrdersUrl(): string
    {
        return $this->getUrl('sales/order/index', ['_query' => [
            'filters' => [MissedOrders::FILTER => $this->getKey()],
        ]]);
    }

    /**
     * Whoever closes the message doesn't see it again for this pause
     */
    public function getKey(): int
    {
        return MissedOrders::getKey((array) $this->pause);
    }

    /**
     * @inheritDoc
     */
    protected function _toHtml()
    {
        $pause = $this->pauseSwitch->getPauses()[0] ?? null;
        if (!$this->pauseSwitch->isPaused() && ($pause['to'] ?? null) !== null
            && strtotime($pause['to']) > time() - self::SHOWN_SECONDS
        ) {
            $this->pause = $pause;
            $this->count = $this->missedOrders->count($pause);
        }
        return $this->count === 0 ? '' : parent::_toHtml();
    }
}

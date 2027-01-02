<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Controller\Adminhtml\Workflow;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use MageOS\Workflows\Model\Execution\RunControl;
use MageOS\Workflows\Model\Suppression\PauseSwitch;
use MageOS\WorkflowsAdminUi\Controller\Adminhtml\AbstractJsonAction;
use Psr\Log\LoggerInterface;

/**
 * Pauses all workflows, or lets them start again.
 *
 * POST paused=1|0, until=2027-01-04 (optional, the day they start again) => {"ok": true, "paused": true,
 * "by": "anna", "at": "…", "until": "…", "message": "…", "openRuns": {"going": 3, "retrying": 2}}. Open runs go on
 * unless someone cancels them with execution/cancelOpen and all=1.
 */
class PauseAll extends AbstractJsonAction implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::enable';

    public function __construct(
        Action\Context $context,
        LoggerInterface $logger,
        private readonly PauseSwitch $pauseSwitch,
        private readonly RunControl $runControl,
        private readonly TimezoneInterface $timezone
    ) {
        parent::__construct($context, $logger);
    }

    /**
     * @inheritDoc
     */
    protected function respond(): array
    {
        $isPaused = $this->getIntParam('paused');
        if ($isPaused !== 0 && $isPaused !== 1) {
            throw new \InvalidArgumentException(
                (string) __('Say if the workflows should be paused (1) or start again (0).')
            );
        }
        $this->pauseSwitch->setPaused((bool) $isPaused, $isPaused ? $this->getEnd() : null);

        return ['ok' => true] + $this->pauseSwitch->getState() + [
            'openRuns' => $this->runControl->countOpen(),
            'message' => (string) ($isPaused
                ? __('All workflows are paused. What happens in the shop meanwhile starts none of them, also not later.')
                : __('The workflows are running again.')),
        ];
    }

    /**
     * The beginning of a day, in the time zone of the shop
     */
    private function getEnd(): ?\DateTimeInterface
    {
        $date = trim((string) $this->getStringParam('until'));
        if ($date === '') {
            return null;
        }
        $timezone = new \DateTimeZone($this->timezone->getConfigTimezone());
        $end = \DateTimeImmutable::createFromFormat('!Y-m-d', $date, $timezone);
        if ($end === false || $end->format('Y-m-d') !== $date || $end->getTimestamp() <= time()) {
            throw new \InvalidArgumentException((string) __('Choose a day after today.'));
        }
        return $end;
    }
}

<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsScheduler\Controller\Adminhtml\Data;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Controller\ResultInterface;
use MageOS\WorkflowsScheduler\Model\QueryRunner;
use MageOS\WorkflowsScheduler\Model\Schedule;
use MageOS\WorkflowsScheduler\Model\ScheduleDescriber;
use MageOS\WorkflowsScheduler\Model\ScheduleStore;

/**
 * What a schedule means, while it is being edited.
 *
 * GET ?trigger_ref[&website_ids[]]
 *   => {valid, error, description, next: ["2026-12-25 09:00", ...], timezone, recordTypes}
 */
class SchedulePreview extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::view';

    private const RUNS = 5;

    public function __construct(
        Action\Context $context,
        private readonly ScheduleStore $scheduleStore,
        private readonly ScheduleDescriber $describer,
        private readonly QueryRunner $queryRunner
    ) {
        parent::__construct($context);
    }

    public function execute(): ResultInterface
    {
        /** @var Json $result */
        $result = $this->resultFactory->create(ResultFactory::TYPE_JSON);
        $triggerRef = $this->getRequest()->getParam('trigger_ref', '');
        $triggerRef = is_string($triggerRef) ? trim($triggerRef) : '';
        $timezone = $this->scheduleStore->getTimezone(
            array_map('intval', (array) $this->getRequest()->getParam('website_ids', []))
        );
        $data = ['valid' => false, 'error' => null, 'description' => '', 'next' => []];

        try {
            if ($triggerRef === '') {
                throw new \InvalidArgumentException((string) __('Choose when the workflow runs.'));
            }
            $upcoming = Schedule::fromTriggerRef($triggerRef)
                ->getUpcoming(new \DateTimeImmutable(), $timezone, self::RUNS);
            $data['description'] = $this->describer->describe($triggerRef);
            $data['next'] = array_map(
                static fn (\DateTimeImmutable $run): string => $run->format('Y-m-d H:i'),
                $upcoming
            );
            $data['valid'] = $upcoming !== [];
            if ($upcoming === []) {
                $data['error'] = (string) __('This schedule has no run in the future. Choose a later date.');
            }
        } catch (\InvalidArgumentException $e) {
            $data['error'] = $e->getMessage();
        }

        return $result->setData($data + [
            'timezone' => $timezone->getName(),
            'recordTypes' => $this->queryRunner->getEntityTypes(),
        ]);
    }
}

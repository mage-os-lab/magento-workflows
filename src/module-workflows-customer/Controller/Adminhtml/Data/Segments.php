<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);


namespace MageOS\WorkflowsCustomer\Controller\Adminhtml\Data;

use Magento\Backend\App\Action;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\Result\JsonFactory;
use Magento\Framework\Exception\LocalizedException;
use MageOS\WorkflowsCustomer\Model\Segment\Segment;
use MageOS\WorkflowsCustomer\Model\Segment\SegmentAccess;
use MageOS\WorkflowsCustomer\Model\Segment\SegmentCatalog;
use MageOS\WorkflowsCustomer\Model\Segment\SegmentQuery;
use Psr\Log\LoggerInterface;

/**
 * Segment picker in the workflow editor. Counts only. Never return matching accounts.
 *
 * @method \Magento\Framework\App\Request\Http getRequest()
 */
class Segments extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'MageOS_Workflows::manage';

    public function __construct(
        Action\Context $context,
        private readonly JsonFactory $json,
        private readonly SegmentCatalog $catalog,
        private readonly SegmentQuery $query,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    public static function isAvailable(AuthorizationInterface $acl): bool
    {
        return $acl->isAllowed(self::ADMIN_RESOURCE)
            && $acl->isAllowed(SegmentAccess::CUSTOMERS) && $acl->isAllowed(SegmentAccess::ORDERS);
    }

    /**
     * @inheritDoc
     */
    protected function _isAllowed(): bool
    {
        return self::isAvailable($this->_authorization);
    }

    public function execute(): Json
    {
        $result = $this->json->create();
        $result->setHeader('Cache-Control', 'private, no-store', true);
        $task = $this->getRequest()->getPostValue('task');
        $canPreview = $this->_authorization->isAllowed('MageOS_Workflows::dry_run');
        if (!$this->_isAllowed() || ($task === 'preview' && !$canPreview)) {
            $result->setHttpResponseCode(403);
            return $result->setData(['error' => (string) __('You do not have permission to do this.')]);
        }
        try {
            $data = match ($task) {
                'options' => ['options' => $this->catalog->options()],
                'choices' => [
                    'websites' => $this->catalog->websites(),
                    'groups' => $this->catalog->groups(),
                    'countries' => $this->catalog->countries(),
                    'maxRules' => Segment::MAX_RULES,
                    'canPreview' => $canPreview,
                ],
                'read' => ['segment' => $this->catalog->get($this->code())],
                'preview' => $this->query->preview($this->criteria()),
                'save' => $this->saveSegment(),
                'remove' => $this->removeSegment(),
                default => throw new LocalizedException(__('Choose a segment operation.')),
            };
            return $result->setData($data);
        } catch (LocalizedException $error) {
            $result->setHttpResponseCode(422);
            return $result->setData(['error' => $error->getMessage()]);
        } catch (\Throwable $error) {
            $this->logger->error('Could not load workflow segments.', ['type' => get_class($error)]);
            $result->setHttpResponseCode(500);
            return $result->setData(['error' => (string) __('Could not load the segment. Please try again.')]);
        }
    }

    private function code(): string
    {
        $code = $this->getRequest()->getPostValue('code');
        return is_string($code) ? $code : '';
    }

    private function criteria(): Segment
    {
        $raw = $this->getRequest()->getPostValue('criteria');
        $data = is_string($raw) && strlen($raw) <= 32768 ? json_decode($raw, true, 8) : null;
        if (!is_array($data) || !is_int($data['websiteId'] ?? null) || !is_string($data['match'] ?? null)
            || !is_array($data['rules'] ?? null) || !is_string($data['name'] ?? '')
        ) {
            throw new LocalizedException(__('Check the segment conditions.'));
        }
        return $this->catalog->prepare($data['websiteId'], $data['match'], $data['rules'], $data['name'] ?? '');
    }

    /**
     * @return array<string, mixed>
     */
    private function saveSegment(): array
    {
        $segment = $this->criteria();
        $this->catalog->save($segment);
        return ['code' => $segment->code, 'options' => $this->catalog->options()];
    }

    /**
     * @return array<string, mixed>
     */
    private function removeSegment(): array
    {
        $this->catalog->remove($this->code());
        return ['options' => $this->catalog->options()];
    }
}

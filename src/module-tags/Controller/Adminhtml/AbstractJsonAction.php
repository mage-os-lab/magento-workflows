<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Tags\Controller\Adminhtml;

use Magento\Backend\App\Action;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

/**
 * Answers in JSON, failures are {"error": "<plain sentence>"} with a 4xx or 5xx status
 */
abstract class AbstractJsonAction extends Action
{
    public function __construct(
        Action\Context $context,
        private readonly LoggerInterface $logger
    ) {
        parent::__construct($context);
    }

    /**
     * @return array<string, mixed>
     * @throws LocalizedException
     */
    abstract protected function respond(): array;

    /**
     * @inheritDoc
     */
    public function execute(): Json
    {
        try {
            return $this->json($this->respond());
        } catch (LocalizedException $e) {
            return $this->json(['error' => $e->getMessage()], 400);
        } catch (\Throwable $e) {
            $this->logger->critical($e);
            return $this->json(['error' => (string) __('Something went wrong. The log has the details.')], 500);
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function json(array $data, int $status = 200): Json
    {
        /** @var Json $result */
        $result = $this->resultFactory->create(ResultFactory::TYPE_JSON);

        return $result->setHttpResponseCode($status)->setData($data);
    }

    protected function getText(string $name): string
    {
        $value = $this->getRequest()->getParam($name);

        return is_scalar($value) ? (string) $value : '';
    }
}

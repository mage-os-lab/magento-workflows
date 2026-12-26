<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Controller\Adminhtml;

use Magento\Backend\App\Action;
use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Exception\AuthorizationException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Framework\Phrase;
use MageOS\Workflows\Api\Data\ValidationMessageInterface;
use MageOS\Workflows\Model\Validation\ValidationMessage;
use Psr\Log\LoggerInterface;

/**
 * Admin endpoint of the editor. Every answer is JSON, failures are
 * {"error": "<plain sentence>"} with a 4xx or 5xx status.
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
     * @return array<string, mixed>|Json
     * @throws LocalizedException
     */
    abstract protected function respond(): array|Json;

    /**
     * The parent answers a missing permission or a lost session with an HTML page
     *
     * @param RequestInterface $request
     * @return \Magento\Framework\App\ResponseInterface|\Magento\Framework\Controller\ResultInterface
     */
    public function dispatch(RequestInterface $request)
    {
        if (!$this->_auth->isLoggedIn()) {
            /** @var \Magento\Framework\App\Request\Http $request */
            $request->setDispatched(true); // the login check sent it on to the login page
            return $this->signedOut();
        }
        if (!$this->_isAllowed()) {
            return $this->failure(403, __('You don\'t have permission to do this.'));
        }
        return parent::dispatch($request);
    }

    /**
     * A form key is only wrong when the session it belongs to ended. The parent sends
     * such a request to the dashboard.
     *
     * @throws InvalidRequestException
     */
    public function _processUrlKeys(): bool
    {
        if (!parent::_processUrlKeys()) {
            /** @var \Magento\Framework\App\Response\Http $response */
            $response = $this->getResponse();
            $response->clearHeader('Location');
            throw new InvalidRequestException($this->signedOut());
        }
        return true;
    }

    /**
     * @inheritDoc
     */
    public function execute(): Json
    {
        try {
            $response = $this->respond();
            return $response instanceof Json ? $response : $this->json($response);
        } catch (NoSuchEntityException $e) {
            return $this->failure(404, $e->getMessage());
        } catch (AuthorizationException $e) {
            return $this->failure(403, $e->getMessage());
        } catch (LocalizedException|\InvalidArgumentException $e) {
            return $this->failure(400, $e->getMessage());
        } catch (\Throwable $e) {
            $this->logger->critical($e);
            return $this->failure(500, __('Something went wrong. The log has the details.'));
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function json(array $data, int $status = 200): Json
    {
        /** @var Json $result */
        $result = $this->resultFactory->create(ResultFactory::TYPE_JSON);

        return $result->setHttpResponseCode($status)->setData($data);
    }

    /**
     * Requests of one admin wait for each other as long as the session is open.
     * Call this first where nothing is written to the session.
     */
    protected function releaseSession(): void
    {
        $this->_getSession()->writeClose();
    }

    protected function failure(int $status, string|Phrase $message): Json
    {
        return $this->json(['error' => (string) $message], $status);
    }

    private function signedOut(): Json
    {
        // A new session has a new form key, so signing in somewhere else isn't enough
        return $this->failure(401, __('You were signed out, so this didn\'t work. Reload the page to sign in again.'));
    }

    /**
     * @throws NoSuchEntityException
     */
    protected function getWorkflowId(): int
    {
        $workflowId = (int) $this->getRequest()->getParam('workflow_id');
        if ($workflowId <= 0) {
            throw new NoSuchEntityException(__('This workflow doesn\'t exist.'));
        }
        return $workflowId;
    }

    protected function getIntParam(string $name): ?int
    {
        $value = $this->getRequest()->getParam($name);

        return is_numeric($value) ? (int) $value : null;
    }

    protected function getStringParam(string $name): ?string
    {
        $value = $this->getRequest()->getParam($name);

        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param ValidationMessageInterface[] $messages
     * @return array<int, array{severity: string, code: string, message: string, step_key: ?string, edge: ?string,
     *     field: ?string}>
     */
    protected function messagesToArray(array $messages): array
    {
        return array_map(ValidationMessage::toArray(...), array_values($messages));
    }
}

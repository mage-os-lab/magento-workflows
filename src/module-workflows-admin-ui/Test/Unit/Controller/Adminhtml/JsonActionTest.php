<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsAdminUi\Test\Unit\Controller\Adminhtml;

use Magento\Framework\App\Request\InvalidRequestException;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use MageOS\WorkflowsAdminUi\Controller\Adminhtml\Workflow\Toggle;
use PHPUnit\Framework\TestCase;

/**
 * The editor shows the "error" of an answer, so every answer has to be JSON,
 * also the ones that Magento gives before the action runs.
 */
class JsonActionTest extends TestCase
{
    public function testSaysThatTheSessionEndedInsteadOfShowingTheLoginPage(): void
    {
        $request = $this->request([]);
        $answer = $this->action($request, loggedIn: false)->dispatch($request);

        $this->assertSame(401, $answer->status);
        $this->assertStringContainsString('You were signed out', $answer->data['error']);
        $this->assertTrue($request->dispatched);
    }

    public function testSaysThatTheSessionEndedWhenTheFormKeyIsWrong(): void
    {
        $action = $this->action($this->request([]), loggedIn: true);
        try {
            $action->_processUrlKeys();
            $this->fail('A wrong form key has to stop the request.');
        } catch (InvalidRequestException $e) {
            $answer = $e->getReplaceResult();
        }

        $this->assertSame(401, $answer->status);
        $this->assertStringContainsString('You were signed out', $answer->data['error']);
        $this->assertSame(['Location'], $action->getResponse()->cleared);
    }

    public function testOnlyTurnsAWorkflowOnOrOffWhenTheRequestSaysWhich(): void
    {
        foreach ([null, 'true', '', '2', '-1', ['1']] as $enabled) {
            $action = $this->action($this->request(['workflow_id' => '7', 'enabled' => $enabled]), loggedIn: true);
            $answer = $action->execute();

            $this->assertSame(400, $answer->status, var_export($enabled, true));
        }
    }

    private function action(RequestInterface $request, bool $loggedIn): Toggle
    {
        $action = (new \ReflectionClass(Toggle::class))->newInstanceWithoutConstructor();
        $properties = [
            '_request' => $request,
            '_response' => new class {
                /** @var string[] */
                public array $cleared = [];

                public function clearHeader(string $name): void
                {
                    $this->cleared[] = $name;
                }

                public function setRedirect(string $url): void
                {
                }
            },
            '_auth' => new class ($loggedIn) {
                public function __construct(private readonly bool $loggedIn)
                {
                }

                public function isLoggedIn(): bool
                {
                    return $this->loggedIn;
                }
            },
            '_formKeyValidator' => new class {
                public function validate(): bool
                {
                    return false;
                }
            },
            'resultFactory' => new class {
                public function create(): Json
                {
                    return new class extends Json {
                        public int $status = 200;

                        /** @var array<string, mixed> */
                        public array $data = [];

                        public function __construct()
                        {
                        }

                        /**
                         * @inheritDoc
                         */
                        public function setHttpResponseCode($httpCode)
                        {
                            $this->status = $httpCode;
                            return $this;
                        }

                        /**
                         * @inheritDoc
                         */
                        public function setData($data, $cycleCheck = false, $options = [])
                        {
                            $this->data = $data;
                            return $this;
                        }
                    };
                }
            },
        ];
        $ignore = new class {
            public function __call(string $name, array $arguments): string
            {
                return '';
            }
        };
        foreach (['_actionFlag', '_session', '_helper', '_backendUrl'] as $name) {
            $properties[$name] = $ignore; // what the real parent needs to redirect
        }
        foreach ($properties as $name => $value) {
            if (property_exists($action, $name)) {
                (new \ReflectionProperty($action, $name))->setValue($action, $value);
            }
        }
        return $action;
    }

    /**
     * @param array<string, mixed> $params
     */
    private function request(array $params): RequestInterface
    {
        return new class ($params) implements RequestInterface {
            public bool $dispatched = false;

            /**
             * @param array<string, mixed> $params
             */
            public function __construct(private array $params)
            {
            }

            public function setDispatched(bool $dispatched): void
            {
                $this->dispatched = $dispatched;
            }

            public function isPost(): bool
            {
                return true;
            }

            /**
             * @inheritDoc
             */
            public function getParam($key, $defaultValue = null)
            {
                return $this->params[$key] ?? $defaultValue;
            }

            public function getQuery(): bool
            {
                return false;
            }

            /**
             * @inheritDoc
             */
            public function getModuleName()
            {
                return '';
            }

            /**
             * @inheritDoc
             */
            public function setModuleName($name)
            {
                return $this;
            }

            /**
             * @inheritDoc
             */
            public function getActionName()
            {
                return '';
            }

            /**
             * @inheritDoc
             */
            public function setActionName($name)
            {
                return $this;
            }

            /**
             * @inheritDoc
             */
            public function setParams(array $params)
            {
                return $this;
            }

            /**
             * @inheritDoc
             */
            public function getParams()
            {
                return $this->params;
            }

            /**
             * @inheritDoc
             */
            public function getCookie($name, $default)
            {
                return $default;
            }

            /**
             * @inheritDoc
             */
            public function isSecure()
            {
                return true;
            }
        };
    }
}

<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Model\Connection;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\RequestOptions;
use Psr\Http\Message\ResponseInterface;

/**
 * Talks to the JSON API of a service at a fixed address. An address that comes
 * from a merchant or an answer needs the checks of the step "Tell Another System".
 */
class ServiceClient
{
    private const TIMEOUT = 15;
    /** A loop over many items soon meets the limit of a service, a short break gets around it */
    private const LONGEST_BREAK = 30;
    private const MAX_ANSWER_BYTES = 8388608;

    public function __construct(
        private readonly Client $httpClient
    ) {
    }

    /**
     * @param array<string, string> $headers
     * @param int $usualBreak seconds, for a service that doesn't say how long to wait at its limit
     * @throws ServiceException when there is no answer
     */
    public function send(
        string $service,
        string $method,
        string $url,
        array $headers = [],
        string $body = '',
        int $usualBreak = 0
    ): ServiceAnswer {
        $options = [
            RequestOptions::HEADERS => $headers,
            RequestOptions::TIMEOUT => self::TIMEOUT,
            RequestOptions::CONNECT_TIMEOUT => 5,
            RequestOptions::HTTP_ERRORS => false,
            // The headers contain the access
            RequestOptions::ALLOW_REDIRECTS => false,
        ];
        if ($body !== '') {
            $options[RequestOptions::BODY] = $body;
        }
        try {
            $response = $this->httpClient->request($method, $url, $options);
            $break = (int) $response->getHeaderLine('Retry-After') ?: $usualBreak;
            if ($response->getStatusCode() === 429 && $break > 0 && $break <= self::LONGEST_BREAK) {
                $this->pause($break);
                $response = $this->httpClient->request($method, $url, $options);
            }
        } catch (ConnectException $e) {
            // Curl knows whether it got as far as sending something
            $isSent = (float) ($e->getHandlerContext()['pretransfer_time'] ?? 0) > 0;
            $message = $isSent
                ? __('%1 didn\'t answer in time.', $service)
                : __('%1 can\'t be reached at the moment.', $service);
            throw new ServiceException($message, true, $isSent);
        } catch (GuzzleException $e) {
            throw new ServiceException(__('The connection to %1 broke off.', $service), true, true);
        }

        return new ServiceAnswer($response->getStatusCode(), $this->decode($response));
    }

    protected function pause(int $seconds): void
    {
        // phpcs:ignore Magento2.Functions.DiscouragedFunction
        sleep($seconds);
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(ResponseInterface $response): array
    {
        $body = (string) $response->getBody();
        $data = strlen($body) <= self::MAX_ANSWER_BYTES ? json_decode($body, true) : null;

        return is_array($data) ? $data : [];
    }
}

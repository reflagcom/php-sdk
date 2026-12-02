<?php

declare(strict_types=1);

namespace Reflag\Internal;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Request;
use JsonException;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\ResponseInterface;
use Reflag\Version;
use stdClass;

/**
 * HTTP calls to Reflag. Validators (ETags) are passed explicitly per request and never stored
 * in shared transport state.
 *
 * @internal
 */
final class Transport
{
    private readonly ClientInterface $http;

    public function __construct(
        private readonly string $baseUrl,
        #[\SensitiveParameter] private readonly string $secretKey,
        float $timeout,
        ?ClientInterface $http = null,
    ) {
        $this->http = $http ?? new Client([
            'timeout' => $timeout,
            'connect_timeout' => min($timeout, 5.0),
            'http_errors' => false,
            'allow_redirects' => ['max' => 3, 'protocols' => ['https', 'http'], 'strict' => true],
        ]);
    }

    /**
     * GET /flags. Returns null for 304 Not Modified, otherwise the decoded body and its ETag.
     *
     * @return array{body: stdClass, etag: ?string}|null
     */
    public function fetchFlags(?string $etag, ?int $waitForVersion): ?array
    {
        $url = $this->baseUrl . 'flags';
        if ($waitForVersion !== null) {
            $url .= '?waitForVersion=' . $waitForVersion;
        }

        $headers = $this->headers() + ['Accept' => 'application/json'];
        if ($etag !== null && $waitForVersion === null) {
            $headers['If-None-Match'] = $etag;
        }

        $response = $this->send(new Request('GET', $url, $headers));
        // 304 must be handled before any generic status check or JSON decoding.
        if ($response->getStatusCode() === 304) {
            return null;
        }

        $this->ensureSuccess($response);
        try {
            $body = Json::decode((string) $response->getBody());
        } catch (JsonException) {
            throw new FetchError('Reflag returned malformed JSON', false, null, $response->getStatusCode());
        }

        if (!$body instanceof stdClass || ($body->success ?? null) !== true) {
            throw new FetchError('Reflag returned an unsuccessful response', false, null, $response->getStatusCode());
        }

        $etagHeader = $response->getHeaderLine('ETag');

        return ['body' => $body, 'etag' => $etagHeader === '' ? null : $etagHeader];
    }

    /** POST /bulk. @param list<array<string, mixed>> $events */
    public function postBulk(array $events): void
    {
        $request = new Request(
            'POST',
            $this->baseUrl . 'bulk',
            $this->headers() + ['Content-Type' => 'application/json'],
            Json::encode(array_map(Events::toWire(...), $events)),
        );
        $this->ensureSuccess($this->send($request));
    }

    /** @return array<string, string> */
    public function headers(): array
    {
        return [
            'Authorization' => 'Bearer ' . $this->secretKey,
            'reflag-sdk-version' => Version::SDK_HEADER,
        ];
    }

    private function send(Request $request): ResponseInterface
    {
        try {
            return $this->http->sendRequest($request);
        } catch (ClientExceptionInterface $error) {
            // Network errors are transient. Do not include the exception message: some
            // clients embed request headers in it.
            throw new FetchError('Request to Reflag failed: ' . $error::class, true);
        }
    }

    private function ensureSuccess(ResponseInterface $response): void
    {
        $status = $response->getStatusCode();
        if ($status >= 200 && $status < 300) {
            return;
        }

        $retryAfter = null;
        $header = $response->getHeaderLine('Retry-After');
        if ($header !== '') {
            if (is_numeric($header)) {
                $retryAfter = max(0.0, (float) $header);
            } elseif (($time = strtotime($header)) !== false) {
                $retryAfter = max(0.0, (float) ($time - time()));
            }
        }

        throw new FetchError(
            "Reflag responded with HTTP {$status}",
            $status === 408 || $status === 429 || $status >= 500,
            $retryAfter,
            $status,
        );
    }
}

<?php

declare(strict_types=1);

namespace Reflag\Fallback;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Request;
use InvalidArgumentException;
use Psr\Http\Client\ClientInterface;
use Reflag\Contracts\FlagsFallbackProvider;
use RuntimeException;

/**
 * Stores the snapshot in Azure Blob Storage through the Blob REST API, authorized with a
 * container SAS URL (`https://<account>.blob.core.windows.net/<container>?sv=…&sig=…`) that
 * grants read, create and write permissions.
 */
final class AzureBlobFallbackProvider implements FlagsFallbackProvider
{
    public const DEFAULT_BLOB_PREFIX = SnapshotJson::DEFAULT_PREFIX;

    private readonly string $containerUrl;

    private readonly string $query;

    private readonly ClientInterface $http;

    public function __construct(
        #[\SensitiveParameter] string $containerSasUrl,
        private readonly string $blobPrefix = self::DEFAULT_BLOB_PREFIX,
        ?ClientInterface $http = null,
        float $timeout = 10.0,
    ) {
        $parts = parse_url($containerSasUrl);
        if ($parts === false || ($parts['scheme'] ?? null) !== 'https' || !isset($parts['host'], $parts['path'], $parts['query'])) {
            throw new InvalidArgumentException('Azure Blob fallback needs an HTTPS container SAS URL');
        }

        $this->containerUrl = 'https://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . rtrim($parts['path'], '/');
        $this->query = $parts['query'];
        $this->http = $http ?? new Client(['timeout' => $timeout, 'http_errors' => false]);
    }

    public function blobName(string $namespace): string
    {
        return SnapshotJson::objectName($this->blobPrefix, $namespace);
    }

    public function load(string $namespace): ?array
    {
        $response = $this->http->sendRequest(new Request('GET', $this->url($namespace), ['x-ms-version' => '2023-11-03']));
        if ($response->getStatusCode() === 404) {
            return null;
        }

        if ($response->getStatusCode() !== 200) {
            throw new RuntimeException('Azure Blob fallback load failed with HTTP ' . $response->getStatusCode());
        }

        return SnapshotJson::decode((string) $response->getBody());
    }

    public function save(string $namespace, array $snapshot): void
    {
        $response = $this->http->sendRequest(new Request('PUT', $this->url($namespace), [
            'x-ms-version' => '2023-11-03',
            'x-ms-blob-type' => 'BlockBlob',
            'Content-Type' => 'application/json',
        ], SnapshotJson::encode($snapshot)));
        if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) {
            throw new RuntimeException('Azure Blob fallback save failed with HTTP ' . $response->getStatusCode());
        }
    }

    private function url(string $namespace): string
    {
        $path = implode('/', array_map('rawurlencode', explode('/', $this->blobName($namespace))));

        return $this->containerUrl . '/' . $path . '?' . $this->query;
    }
}

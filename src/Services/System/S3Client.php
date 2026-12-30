<?php

declare(strict_types=1);

namespace App\Services\System;

use App\Settings\SystemSettings\BackupSettings;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/** S3 PutObject, ListObjectsV2 and DeleteObject over the application's HTTP client. */
final readonly class S3Client
{
    public function __construct(private HttpClientInterface $http)
    {
    }

    public function putFile(BackupSettings $settings, string $key, string $path): string
    {
        $hash = hash_file('sha256', $path);
        $length = filesize($path);
        if ($hash === false || !$length || !($stream = fopen($path, 'rb'))) {
            throw new \RuntimeException('Cannot read backup.');
        }
        try {
            $this->request($settings, 'PUT', $key, body: $stream, hash: $hash, length: $length);
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        return $hash;
    }

    public function putManifest(BackupSettings $settings, string $key, array $manifest): void
    {
        $this->request($settings, 'PUT', $key, body: json_encode($manifest, JSON_THROW_ON_ERROR));
    }

    public function deleteObject(BackupSettings $settings, string $key): void
    {
        $this->request($settings, 'DELETE', $key);
    }

    /** @return \Generator<string, \DateTimeImmutable> */
    public function listObjects(BackupSettings $settings, string $prefix): \Generator
    {
        $query = ['list-type' => '2', 'prefix' => $prefix];
        do {
            $xml = $this->request($settings, 'GET', '', $query);
            $doc = new \DOMDocument();
            if ($xml === '' || !$doc->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)
                || $doc->doctype !== null || $doc->documentElement?->localName !== 'ListBucketResult') {
                throw new \RuntimeException('Invalid S3 listing.');
            }
            foreach ($doc->getElementsByTagName('Contents') as $object) {
                $key = $object->getElementsByTagName('Key')->item(0)?->textContent;
                $modified = $object->getElementsByTagName('LastModified')->item(0)?->textContent;
                if ($key === null || $modified === null || !preg_match('/\A\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d+)?Z\z/', $modified)) {
                    continue;
                }
                yield $key => new \DateTimeImmutable($modified);
            }

            if ($doc->getElementsByTagName('IsTruncated')->item(0)?->textContent !== 'true') {
                return;
            }
            $token = $doc->getElementsByTagName('NextContinuationToken')->item(0)?->textContent;
            if ($token === null || $token === '' || $token === ($query['continuation-token'] ?? null)) {
                throw new \RuntimeException('Invalid S3 continuation token.');
            }
            $query['continuation-token'] = $token;
        } while (true);
    }

    /**
     * Sign exactly the request target sent over the wire. No redirects: never forward the archive or
     * authentication headers to a different endpoint. Never include response bodies in exceptions.
     *
     * @param string|resource $body
     * @param array<string, string> $query
     */
    private function request(
        #[\SensitiveParameter] BackupSettings $settings,
        string $method,
        string $key,
        array $query = [],
        mixed $body = '',
        ?string $hash = null,
        ?int $length = null,
    ): string {
        $endpoint = parse_url($settings->endpoint);
        $host = ($settings->pathStyle ? '' : $settings->bucket.'.').strtolower($endpoint['host']);
        $defaultPort = $endpoint['scheme'] === 'https' ? 443 : 80;
        if (($endpoint['port'] ?? $defaultPort) !== $defaultPort) {
            $host .= ':'.$endpoint['port'];
        }
        $path = ($settings->pathStyle ? '/'.$settings->bucket : '').'/'.implode('/', array_map('rawurlencode', explode('/', $key)));
        ksort($query);
        $queryString = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        $url = $endpoint['scheme'].'://'.$host.$path.($queryString === '' ? '' : '?'.$queryString);

        $timestamp = gmdate('Ymd\THis\Z');
        $date = substr($timestamp, 0, 8);
        $hash ??= hash('sha256', $body);
        $signed = 'host;x-amz-content-sha256;x-amz-date';
        $headers = "host:$host\nx-amz-content-sha256:$hash\nx-amz-date:$timestamp\n";
        $canonical = "$method\n$path\n$queryString\n$headers\n$signed\n$hash";
        $scope = $date.'/'.$settings->region.'/s3/aws4_request';
        $stringToSign = "AWS4-HMAC-SHA256\n$timestamp\n$scope\n".hash('sha256', $canonical);
        $signingKey = 'AWS4'.$settings->secretKey;
        foreach (explode('/', $scope) as $part) {
            $signingKey = hash_hmac('sha256', $part, $signingKey, true);
        }
        $signature = hash_hmac('sha256', $stringToSign, $signingKey);
        $requestHeaders = [
            'Host' => $host,
            'X-Amz-Date' => $timestamp,
            'X-Amz-Content-Sha256' => $hash,
            'Authorization' => "AWS4-HMAC-SHA256 Credential={$settings->accessKey}/$scope, SignedHeaders=$signed, Signature=$signature",
        ];
        if ($method === 'PUT') {
            $requestHeaders['Content-Length'] = (string) ($length ?? strlen($body));
            $requestHeaders['Content-Type'] = $length === null ? 'application/json' : 'application/zip';
        }
        $response = $this->http->request($method, $url, [
            'headers' => $requestHeaders,
            'body' => $body,
            'max_redirects' => 0,
            'timeout' => 120,
            'max_duration' => 1800,
            'extra' => ['trace_content' => false],
        ]);
        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) {
            throw new \RuntimeException('S3 request failed (HTTP '.$status.').');
        }

        return $method === 'GET' ? $response->getContent(false) : '';
    }
}

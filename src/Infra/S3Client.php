<?php

namespace App\Infra;

use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Minimal S3 reader (SeaweedFS): path-style GET signed with AWS Signature V4.
 * Kept dependency-free on purpose: the panel only needs to fetch images.
 */
final class S3Client
{
    private const REGION = 'us-east-1';
    private const SERVICE = 's3';
    private const PAYLOAD = 'UNSIGNED-PAYLOAD';

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly string $endpoint,
        private readonly string $accessKey,
        private readonly string $secretKey,
        private readonly string $bucket,
    ) {
    }

    public function getObject(string $key): string
    {
        [$url, $headers] = $this->signedRequest('GET', $key, new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $response = $this->http->request('GET', $url, ['headers' => $headers, 'timeout' => 15]);

        return $response->getContent();
    }

    /**
     * @return array{0: string, 1: array<string, string>} [url, headers]
     */
    public function signedRequest(string $method, string $key, \DateTimeImmutable $now): array
    {
        $parts = parse_url(rtrim($this->endpoint, '/'));
        $host = $parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
        $path = '/'.$this->bucket.'/'.implode('/', array_map('rawurlencode', explode('/', ltrim($key, '/'))));

        $amzDate = $now->format('Ymd\THis\Z');
        $date = $now->format('Ymd');
        $headers = [
            'host' => $host,
            'x-amz-content-sha256' => self::PAYLOAD,
            'x-amz-date' => $amzDate,
        ];
        ksort($headers);

        $canonicalHeaders = '';
        foreach ($headers as $name => $value) {
            $canonicalHeaders .= $name.':'.trim($value)."\n";
        }
        $signedHeaders = implode(';', array_keys($headers));

        $canonicalRequest = implode("\n", [$method, $path, '', $canonicalHeaders, $signedHeaders, self::PAYLOAD]);
        $scope = $date.'/'.self::REGION.'/'.self::SERVICE.'/aws4_request';
        $stringToSign = implode("\n", ['AWS4-HMAC-SHA256', $amzDate, $scope, hash('sha256', $canonicalRequest)]);

        $kDate = hash_hmac('sha256', $date, 'AWS4'.$this->secretKey, true);
        $kRegion = hash_hmac('sha256', self::REGION, $kDate, true);
        $kService = hash_hmac('sha256', self::SERVICE, $kRegion, true);
        $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
        $signature = hash_hmac('sha256', $stringToSign, $kSigning);

        $headers['authorization'] = sprintf(
            'AWS4-HMAC-SHA256 Credential=%s/%s, SignedHeaders=%s, Signature=%s',
            $this->accessKey, $scope, $signedHeaders, $signature,
        );
        unset($headers['host']); // set by the HTTP client from the URL

        return [($parts['scheme'] ?? 'http').'://'.$host.$path, $headers];
    }
}

<?php

namespace DnsManager\Http;

/** Signature Version 4 of the AWS APIs. */
final class AwsSignature
{
    public function __construct(
        private readonly string $keyId,
        private readonly string $secret,
        private readonly string $region,
        private readonly string $service,
    ) {
    }

    /** The query string in the only order and encoding that can be signed. */
    public static function query(array $parameters): string
    {
        ksort($parameters, SORT_STRING);

        return http_build_query($parameters, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * @param string $url with a query string of query()
     * @param array<string, string> $headers
     * @return array<string, string> the headers to send; the host is signed as well
     */
    public function sign(string $method, string $url, array $headers, string $body, ?int $time = null): array
    {
        $date = gmdate('Ymd\THis\Z', $time ?? time());
        $day = substr($date, 0, 8);
        $parts = parse_url($url);
        $headers['X-Amz-Date'] = $date;

        $signed = ['host' => $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '')];
        foreach ($headers as $name => $value) {
            $signed[strtolower($name)] = trim($value);
        }
        ksort($signed, SORT_STRING);
        $names = implode(';', array_keys($signed));
        $lines = '';
        foreach ($signed as $name => $value) {
            $lines .= "$name:$value\n";
        }
        $request = implode("\n", [$method, $parts['path'] ?? '/', $parts['query'] ?? '', $lines, $names, hash('sha256', $body)]);

        $scope = "$day/{$this->region}/{$this->service}/aws4_request";
        $key = 'AWS4' . $this->secret;
        foreach (explode('/', $scope) as $part) {
            $key = hash_hmac('sha256', $part, $key, true);
        }
        $signature = hash_hmac('sha256', "AWS4-HMAC-SHA256\n$date\n$scope\n" . hash('sha256', $request), $key);
        $headers['Authorization'] = "AWS4-HMAC-SHA256 Credential={$this->keyId}/$scope, SignedHeaders=$names, Signature=$signature";

        return $headers;
    }
}

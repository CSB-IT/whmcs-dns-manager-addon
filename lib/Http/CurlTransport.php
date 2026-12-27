<?php

namespace DnsManager\Http;

use DnsManager\Exception\BackendUnavailable;

final class CurlTransport implements Transport
{
    public function __construct(
        private readonly int $timeout = 15,
        private readonly int $connectTimeout = 5,
    ) {
    }

    public function send(string $method, string $url, array $headers = [], ?string $body = null): Response
    {
        $curl = curl_init($url);
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_NOPROXY => 'localhost,127.0.0.1,::1',
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeout,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_USERAGENT => 'WHMCS-DnsManager',
        ]);
        if ($body !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
        }
        $answer = curl_exec($curl);
        if (!is_string($answer)) {
            throw new BackendUnavailable('No answer from the DNS backend: ' . curl_error($curl));
        }

        return new Response((int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $answer);
    }
}

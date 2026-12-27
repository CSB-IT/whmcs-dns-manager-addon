<?php

namespace DnsManager\Http;

use DnsManager\Exception\BackendUnavailable;

interface Transport
{
    /**
     * @param array<string, string> $headers
     * @throws BackendUnavailable when there is no answer
     */
    public function send(string $method, string $url, array $headers = [], ?string $body = null): Response;
}

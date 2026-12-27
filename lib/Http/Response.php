<?php

namespace DnsManager\Http;

final class Response
{
    public function __construct(
        public readonly int $status,
        public readonly string $body,
    ) {
    }

    public function json(): ?array
    {
        $data = json_decode($this->body, true);

        return is_array($data) ? $data : null;
    }
}

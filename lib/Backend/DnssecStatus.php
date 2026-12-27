<?php

namespace DnsManager\Backend;

final class DnssecStatus
{
    /**
     * @param list<array{type: string, algorithm: string, dnskey: string}> $keys the active ones
     * @param list<string> $ds "key tag, algorithm, digest type, digest", for the registry
     */
    public function __construct(
        public readonly bool $enabled,
        public readonly array $keys = [],
        public readonly array $ds = [],
    ) {
    }
}

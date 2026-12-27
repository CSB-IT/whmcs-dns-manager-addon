<?php

namespace DnsManager\Backend;

/** What a backend can do, for the parts of the module that have to adapt. */
final class Capabilities
{
    /** @param list<string> $types the record types it accepts, of Rdata::TYPES */
    public function __construct(
        public readonly array $types,
        /** It implements DnssecBackend. */
        public readonly bool $dnssec,
        /** The provider picks the nameservers of each zone (Cloudflare, Route 53), instead of our settings. */
        public readonly bool $assignsNameservers,
        /** A change is served as soon as the call returns, apart from caches. */
        public readonly bool $immediate,
    ) {
    }
}

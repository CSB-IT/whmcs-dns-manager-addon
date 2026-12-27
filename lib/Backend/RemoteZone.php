<?php

namespace DnsManager\Backend;

/** A zone as its backend knows it. */
final class RemoteZone
{
    /** @param list<string> $nameservers for a backend that has them beside the records of the zone */
    public function __construct(
        public readonly string $name,
        /** What the backend's API calls the zone. */
        public readonly string $id,
        public readonly array $nameservers = [],
    ) {
    }
}

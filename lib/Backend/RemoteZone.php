<?php

namespace DnsManager\Backend;

/** A zone as its backend knows it. */
final class RemoteZone
{
    public function __construct(
        public readonly string $name,
        /** What the backend's API calls the zone. */
        public readonly string $id,
    ) {
    }
}

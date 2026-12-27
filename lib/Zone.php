<?php

namespace DnsManager;

use DnsManager\Backend\RemoteZone;

/** A zone one of the backends holds; from Dns::zones(). */
final class Zone
{
    public readonly string $name;

    public function __construct(
        public readonly RemoteZone $remote,
        public readonly int $backendId,
    ) {
        $this->name = $remote->name;
    }
}

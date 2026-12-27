<?php

namespace DnsManager\Backend;

/** A backend that signs zones itself. */
interface DnssecBackend extends Backend
{
    public function dnssec(RemoteZone $zone): DnssecStatus;

    /** Signs the zone; a signed zone keeps its keys. */
    public function enableDnssec(RemoteZone $zone): DnssecStatus;

    /** Drops the keys. The DS records must have left the registry before. */
    public function disableDnssec(RemoteZone $zone): void;
}

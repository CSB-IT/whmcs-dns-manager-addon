<?php

namespace DnsManager\Backend;

use DnsManager\Exception\BackendRejected;
use DnsManager\Exception\BackendUnavailable;
use DnsManager\Exception\ZoneExists;
use DnsManager\Exception\ZoneNotFound;
use DnsManager\RecordSet;

/**
 * A DNS server or service that holds zones. Every implementation has to pass tests/contract.php.
 *
 * Any method may throw BackendUnavailable (no usable answer, nothing is known) and BackendRejected
 * (refused for good). Names and contents are in the module's canonical form (Name, Rdata).
 */
interface Backend
{
    /** Its name, for the admin page. */
    public static function label(): string;

    /**
     * The settings the backend is created with, for the admin page.
     *
     * @return array<string, array{label: string, help: string, default: string, secret: bool, optional?: bool, options?: list<string>}>
     */
    public static function fields(): array;

    public function capabilities(): Capabilities;

    /** Null only when the backend said that it does not have the zone. */
    public function findZone(string $name): ?RemoteZone;

    /** @return list<RemoteZone> */
    public function zones(): array;

    /**
     * If the records are refused, no zone is left behind.
     *
     * @param RecordSet[] $sets everything the zone starts with, SOA and NS included unless the backend makes them
     * @throws ZoneExists
     */
    public function createZone(string $name, array $sets): RemoteZone;

    /** Deleting a zone that is gone already is not an error. */
    public function deleteZone(RemoteZone $zone): void;

    /**
     * @return list<RecordSet>
     * @throws ZoneNotFound
     */
    public function recordSets(RemoteZone $zone): array;

    /**
     * Makes each given set look like this in the zone; an empty set is deleted. All or nothing
     * where the backend can do that. The SOA serial is the backend's business.
     *
     * @param RecordSet[] $sets
     * @throws ZoneNotFound
     */
    public function apply(RemoteZone $zone, array $sets): void;

    /** Prepares a zone that was made by other software, e.g. so that its serial is kept up. */
    public function adoptZone(RemoteZone $zone): void;

    /** Throws when the settings do not work. */
    public function check(): void;
}

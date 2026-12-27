<?php

namespace DnsManager\Backend;

use DnsManager\Rdata;
use DnsManager\Record;

/** What a backend can do, for the parts of the module that have to adapt. */
final class Capabilities
{
    /**
     * @param list<string> $types the record types it accepts, of Rdata::TYPES
     * @param list<string>|null $otherTypes further types it can be given back when a zone is restored; null: all
     */
    public function __construct(
        public readonly array $types,
        /** It implements DnssecBackend. */
        public readonly bool $dnssec,
        /** The provider makes the SOA and the NS records of each zone (Cloudflare, Route 53), instead of our settings. */
        public readonly bool $assignsNameservers,
        /** A change is served as soon as the call returns, apart from caches. */
        public readonly bool $immediate,
        /** Records can be in the zone without being answered. */
        public readonly bool $disabledRecords = true,
        /** Longer TTLs are shortened to this. */
        public readonly int $maxTtl = Record::MAX_TTL,
        public readonly ?array $otherTypes = null,
        /** An ALIAS can only be at the name of the zone itself. */
        public readonly bool $aliasOfZoneOnly = false,
    ) {
    }

    /** Whether the record can be written into the zone. */
    public function holds(Record $record, string $zone): bool
    {
        if ($this->fixed($record->name, $record->type, $zone) || ($record->disabled && !$this->disabledRecords)) {
            return false;
        }

        return in_array($record->type, Rdata::TYPES, true)
            ? $this->accepts($record->name, $record->type, $zone)
            : $this->otherTypes === null || in_array($record->type, $this->otherTypes, true);
    }

    /** Whether a record of one of the module's types can be at this name. */
    public function accepts(string $name, string $type, string $zone): bool
    {
        return in_array($type, $this->types, true) && !($type === 'ALIAS' && $this->aliasOfZoneOnly && $name !== $zone);
    }

    /** Whether the records of this name and type are the provider's: the SOA and the zone's own NS records. */
    public function fixed(string $name, string $type, string $zone): bool
    {
        return $this->assignsNameservers && $name === $zone && ($type === 'SOA' || $type === 'NS');
    }
}

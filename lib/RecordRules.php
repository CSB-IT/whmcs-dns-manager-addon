<?php

namespace DnsManager;

use DnsManager\Backend\Capabilities;
use DnsManager\Exception\ValidationException;

/** What holds for the records of a zone together. */
final class RecordRules
{
    /**
     * Checks records that are to be written into a zone, on their own and among each other.
     *
     * @param Record[] $records
     */
    public static function check(string $zone, array $records): void
    {
        $seen = [];
        foreach ($records as $record) {
            self::inZone($zone, $record);
            self::alone($record, $seen[$record->name] ?? []);
            $seen[$record->name][] = $record;
        }
    }

    public static function inZone(string $zone, Record $record): void
    {
        if (!Name::isWithin($record->name, $zone)) {
            throw new ValidationException('NAME_NOT_IN_ZONE', "{$record->name} is not in the zone $zone", 'name');
        }
        if ($record->type === 'SOA') {
            throw new ValidationException('INVALID_TYPE', 'The SOA record cannot be edited', 'type');
        }
        if ($record->type === 'CNAME' && $record->name === $zone) {
            throw new ValidationException('CNAME_CONFLICT', 'The zone itself cannot be a CNAME, use ALIAS', 'type');
        }
    }

    /** @param RecordSet[] $sets that are to be written into the zone, or deleted if empty */
    public static function supported(Capabilities $backend, string $zone, array $sets): void
    {
        foreach ($sets as $set) {
            if ($backend->fixed($set->name, $set->type, $zone)) {
                throw new ValidationException('NS_FIXED', 'The DNS provider sets the nameservers of the zone', 'type');
            }
            if ($set->records && !$backend->accepts($set->name, $set->type, $zone)) {
                throw new ValidationException('INVALID_TYPE', "The DNS server of this zone cannot have a record of type {$set->type} at {$set->name}", 'type');
            }
        }
    }

    /**
     * A name with a CNAME has no other record, and nothing is there twice.
     *
     * @param Record[] $others the records of the same name
     */
    public static function alone(Record $record, array $others): void
    {
        foreach ($others as $other) {
            if ($record->equals($other)) {
                throw new ValidationException('DUPLICATE', "The record is in the zone already: {$record->line()}");
            }
            if ($record->type === 'CNAME' || $other->type === 'CNAME') {
                throw new ValidationException('CNAME_CONFLICT', "{$record->name} already has a record that a CNAME cannot be next to: {$other->line()}", 'name');
            }
        }
    }

    /**
     * Why another module may not add the record by itself, or null. Replacing or joining the mail
     * records of somebody is a decision, not a provisioning step.
     *
     * @param Record[] $others the records of the same name
     */
    public static function conflict(Record $record, array $others): ?string
    {
        $kind = self::kind($record);
        foreach ($others as $other) {
            $clash = $record->type === 'CNAME' || $other->type === 'CNAME'
                || ($record->type === 'MX' && $other->type === 'MX')
                || ($kind !== null && $kind === self::kind($other));
            if ($clash) {
                return "the name already has {$other->type} {$other->content}";
            }
        }

        return null;
    }

    /** The kinds of TXT records a name should have only one of. */
    public static function kind(Record $record): ?string
    {
        if ($record->type !== 'TXT') {
            return null;
        }

        return preg_match('/^\s*v=(spf1|dmarc1|dkim1)\b/i', $record->content, $m) ? strtolower($m[1]) : null;
    }
}

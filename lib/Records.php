<?php

namespace DnsManager;

use DnsManager\Backend\Backend;
use DnsManager\Exception\DnsException;
use DnsManager\Exception\RecordNotFound;
use DnsManager\Exception\ValidationException;

/**
 * The records of one zone; from Dns::records(). Every write reads the zone again under a lock, and
 * reaches the backend as one request. $source names the module or page, for the audit log.
 */
final class Records
{
    public function __construct(
        private readonly Zone $zone,
        private readonly Backend $backend,
        private readonly Lock $lock,
        private readonly Audit $audit,
    ) {
    }

    /** @return list<Record> */
    public function all(): array
    {
        return array_merge(...array_map(static fn (RecordSet $set): array => $set->records, $this->backend->recordSets($this->zone->remote)));
    }

    /**
     * For other modules: adds the records that are missing. Safe to repeat; never changes or joins
     * anything that is there, but reports it as a conflict (a CNAME at the name, another MX, SPF,
     * DKIM or DMARC record).
     *
     * @param Record[] $records
     */
    public function ensure(array $records, string $source): EnsureResult
    {
        foreach ($records as $record) {
            RecordRules::inZone($this->zone->name, $record);
        }

        return $this->write('records ensured', $source, function (RecordList $list) use ($records): EnsureResult {
            $added = $present = $conflicts = [];
            foreach ($records as $record) {
                if ($list->has($record)) {
                    $present[] = $record;
                } elseif (($reason = RecordRules::conflict($record, $list->named($record->name))) !== null) {
                    $conflicts[] = ['record' => $record, 'reason' => $reason];
                } else {
                    // a set has one TTL: that of the records already there wins
                    $list->add($record, keepTtl: true);
                    $added[] = $record;
                }
            }

            return new EnsureResult($added, $present, $conflicts);
        });
    }

    /**
     * For other modules: makes the record the only one of its name and type, e.g. a validation CNAME
     * with a new target. Returns whether anything had to be changed.
     */
    public function put(Record $record, string $source): bool
    {
        RecordRules::inZone($this->zone->name, $record);
        $record = $record->withTtl(min($record->ttl, $this->backend->capabilities()->maxTtl));

        return $this->write('record put', $source, function (RecordList $list) use ($record): bool {
            $same = $list->ofSet($record->name, $record->type);
            if (count($same) === 1 && $same[0]->equals($record) && $same[0]->ttl === $record->ttl && !$same[0]->disabled) {
                return false;
            }
            foreach ($same as $old) {
                $list->remove($old);
            }
            RecordRules::alone($record, $list->named($record->name));
            $list->add($record);

            return true;
        });
    }

    /** @param Record[] $records all of them, or none if one is wrong */
    public function add(array $records, string $source): void
    {
        $this->write('records added', $source, function (RecordList $list) use ($records): void {
            foreach ($records as $record) {
                RecordRules::inZone($this->zone->name, $record);
                RecordRules::alone($record, $list->named($record->name));
                $list->add($record);
            }
        });
    }

    /**
     * @param string $id Record::id() of the record to change
     * @throws RecordNotFound also when somebody has changed it in the meantime
     */
    public function edit(string $id, Record $record, string $source): void
    {
        $this->write('record edited', $source, function (RecordList $list) use ($id, $record): void {
            $old = $list->byId($id);
            RecordRules::inZone($this->zone->name, $record);
            $list->remove($old);
            RecordRules::alone($record, $list->named($record->name));
            $list->add($record->withDisabled($old->disabled));
            $this->keepNameservers($list);
        });
    }

    /**
     * @param string[] $ids
     * @throws RecordNotFound
     */
    public function remove(array $ids, string $source): void
    {
        $this->write('records removed', $source, function (RecordList $list) use ($ids): void {
            foreach (array_unique($ids) as $id) {
                $list->remove($list->byId($id));
            }
            $this->keepNameservers($list);
        });
    }

    /**
     * Makes these all the records of the zone, e.g. from a zone file. The SOA and records of types
     * the module cannot write stay, and so do the nameservers of the zone if none are given.
     *
     * @param Record[] $records
     * @param bool $keepDelegations the NS records of subdomains stay too
     */
    public function replace(array $records, string $source, bool $keepDelegations = false): void
    {
        $zone = $this->zone->name;
        RecordRules::check($zone, $records);
        $nameservers = array_filter($records, static fn (Record $record): bool => $record->type === 'NS' && $record->name === $zone);
        $this->write('records replaced', $source, static function (RecordList $list) use ($records, $zone, $nameservers, $keepDelegations): void {
            foreach ($list->all() as $old) {
                $keep = $old->type === 'NS' && ($old->name === $zone ? !$nameservers : $keepDelegations);
                if (in_array($old->type, Rdata::TYPES, true) && !$keep) {
                    $list->remove($old);
                }
            }
            self::addAll($list, $records);
        });
    }

    /**
     * Writes the records over those of the same name and type; the other records stay. Where a CNAME
     * meets other records of the name, the new ones win as well, but NS records are never dropped.
     *
     * @param Record[] $records
     */
    public function merge(array $records, string $source): void
    {
        RecordRules::check($this->zone->name, $records);
        $this->write('records merged', $source, static function (RecordList $list) use ($records): void {
            foreach ($records as $record) {
                foreach ($list->named($record->name) as $old) {
                    $same = $old->type === $record->type;
                    if ($same || $old->type === 'CNAME' || ($record->type === 'CNAME' && $old->type !== 'NS')) {
                        $list->remove($old);
                    }
                }
            }
            self::addAll($list, $records);
        });
    }

    /** @param Record[] $records */
    private static function addAll(RecordList $list, array $records): void
    {
        foreach ($records as $record) {
            RecordRules::alone($record, $list->named($record->name));
            $list->add($record);
        }
    }

    private function keepNameservers(RecordList $list): void
    {
        if (!$list->ofSet($this->zone->name, 'NS')) {
            throw new ValidationException('NS_REQUIRED', 'The zone needs at least one NS record', 'type');
        }
    }

    /**
     * @template T
     * @param callable(RecordList): T $change
     * @return T
     */
    private function write(string $action, string $source, callable $change): mixed
    {
        return $this->lock->zone($this->zone->name, function () use ($action, $source, $change): mixed {
            $list = new RecordList($this->backend->recordSets($this->zone->remote));
            $result = $change($list);
            $changed = $list->changedSets();
            if ($changed) {
                RecordRules::supported($this->backend->capabilities(), $this->zone->name, $changed);
                try {
                    $this->backend->apply($this->zone->remote, $changed);
                } catch (DnsException $e) {
                    if ($e->partly) {
                        $this->audit->log($this->zone->name, "$action, only a part", $source, $list->difference());
                    }
                    throw $e;
                }
                $this->audit->log($this->zone->name, $action, $source, $list->difference());
            }

            return $result;
        });
    }
}

<?php

namespace DnsManager;

use DnsManager\Backend\Capabilities;
use DnsManager\Backend\RemoteZone;
use DnsManager\Exception\BackendUnavailable;
use DnsManager\Exception\ValidationException;
use DnsManager\Exception\ZoneExists;
use DnsManager\Exception\ZoneIncomplete;

/** The zones of all backends. */
final class Zones
{
    public function __construct(
        private readonly Backends $backends,
        private readonly Ownership $ownership,
        private readonly Snapshots $snapshots,
        private readonly Settings $settings,
        private readonly Lock $lock,
        private readonly Audit $audit,
    ) {
    }

    /**
     * The zone of exactly this name, or null when no backend has it. A backend that cannot be asked
     * is an exception (BackendUnavailable), never null.
     */
    public function find(string $name): ?Zone
    {
        $name = Name::zone($name);
        $assigned = $this->ownership->backendId($name);
        foreach ($assigned !== null ? [$assigned] : $this->backends->ids() as $id) {
            $remote = $this->backends->get($id)->findZone($name);
            if ($remote !== null) {
                return new Zone($remote, $id);
            }
        }

        return null;
    }

    /** The zone a name is answered from: its own, or that of the nearest parent. */
    public function findFor(string $name): ?Zone
    {
        foreach (Name::zoneCandidates(Name::record($name)) as $candidate) {
            // "*" and names like "-x" can be records, but not zones
            $zone = Name::tryZone($candidate) === null ? null : $this->find($candidate);
            if ($zone !== null) {
                return $zone;
            }
        }

        return null;
    }

    /**
     * Creates a zone with SOA and NS records and the given ones. NS records for the zone itself
     * among them take the place of the default nameservers, or are left out if the provider picks those.
     *
     * @param Record[] $records
     * @throws ZoneExists
     */
    public function create(string $name, array $records = [], ?Owner $owner = null, string $source = 'api', ?int $backendId = null): Zone
    {
        $name = Name::zone($name);
        $backendId ??= $this->backends->defaultId();
        RecordRules::check($name, $records);
        $this->checkTypes($backendId, $name, $records);

        return $this->lock->zone($name, function () use ($name, $records, $owner, $source, $backendId): Zone {
            // also when another backend has it: a name has one zone
            $all = [...$this->basicRecords($name, $backendId, $records), ...$records];
            $remote = $this->make($name, $backendId, RecordSet::group($all), $owner ?? Owner::none());
            $this->audit->log($name, 'zone created', $source, ['records' => self::lines($records)]);

            return new Zone($remote, $backendId);
        });
    }

    /**
     * Why the client cannot get a new zone of this name, or null. A zone takes its name and all below
     * it away from the zones above, so somebody else must not have any of those. For everything that
     * creates zones on behalf of clients; create() itself does not ask.
     */
    public function refusal(string $name, int $clientId): ?string
    {
        $name = Name::zone($name);
        $holder = $this->ownership->activeHolder($name, $clientId);
        if ($holder !== null) {
            return $holder['client'] === $clientId ? null : "client #{$holder['client']} has {$holder['domain']} as an Active domain";
        }
        if ($this->ownership->isExtension($name)) {
            return 'it is a domain extension';
        }
        $parent = explode('.', $name, 2)[1];
        $above = str_contains($parent, '.') ? $this->findFor($parent) : null;

        return $above === null || $this->ownership->clientOf($above->name) === $clientId ? null : "it is below the zone {$above->name}, which is not the client's";
    }

    /**
     * Takes the zone off its backend at once. Its records are kept for a while, see Snapshots.
     *
     * @param (callable(): bool)|null $still asked when nobody else can change the zone any more; false keeps it
     * @return bool whether it was deleted
     */
    public function delete(Zone $zone, string $reason, string $source = 'api', ?callable $still = null): bool
    {
        return $this->lock->zone($zone->name, function () use ($zone, $reason, $source, $still): bool {
            if ($still && !$still()) {
                return false;
            }
            $backend = $this->backends->get($zone->backendId);
            $snapshot = $this->snapshots->take($zone, $backend->recordSets($zone->remote), $reason);
            $backend->deleteZone($zone->remote);
            $this->ownership->forget($zone->name);
            $this->audit->log($zone->name, 'zone deleted', $source, ['reason' => $reason, 'snapshot' => $snapshot]);

            return true;
        });
    }

    /**
     * Creates a deleted zone again with the records it had, for its last owner or a new one. DNSSEC
     * has to be enabled again, with new keys. A provider that picks the nameservers may pick others.
     */
    public function restore(int $snapshotId, string $source = 'api', ?Owner $owner = null): Zone
    {
        $snapshot = $this->snapshots->get($snapshotId);
        $owner ??= $snapshot->owner;

        return $this->lock->zone($snapshot->zone, function () use ($snapshot, $source, $owner): Zone {
            $remote = $this->make($snapshot->zone, $snapshot->backendId, $snapshot->sets, $owner);
            $can = $this->backends->get($snapshot->backendId)->capabilities();
            $lost = array_filter(array_merge(...array_column($snapshot->sets, 'records')), static fn (Record $record): bool => !$can->holds($record, $snapshot->zone));
            $this->audit->log($snapshot->zone, 'zone restored', $source, ['snapshot' => $snapshot->id] + ($lost ? ['left out' => self::lines($lost)] : []));

            return new Zone($remote, $snapshot->backendId);
        });
    }

    /**
     * Takes a zone that a backend has into the module's care: from now on it belongs to $owner, and
     * its serial and DNSSEC data are kept up.
     */
    public function adopt(Zone $zone, Owner $owner, string $source): void
    {
        $this->backends->get($zone->backendId)->adoptZone($zone->remote);
        $this->assign($zone, $owner, $source);
    }

    public function assign(Zone $zone, Owner $owner, string $source): void
    {
        $before = $this->ownership->of($zone->name);
        $this->ownership->assign($zone->name, $zone->backendId, $owner);
        $this->audit->log($zone->name, 'zone assigned', $source, ['from' => (string) $before, 'to' => (string) $owner]);
    }

    /** Every zone on the backends. @return list<Zone> sorted by name */
    public function all(): array
    {
        $zones = [];
        foreach ($this->backends->ids() as $id) {
            foreach ($this->backends->get($id)->zones() as $remote) {
                $zones[] = new Zone($remote, $id);
            }
        }
        usort($zones, static fn (Zone $a, Zone $b): int => strcmp($a->name, $b->name));

        return $zones;
    }

    /** The zone as a zone file. */
    public function export(Zone $zone): string
    {
        return ZoneFile::write($zone->name, $this->backends->get($zone->backendId)->recordSets($zone->remote));
    }

    /** @return list<string> the nameservers of the zone, as the zone itself has them */
    public function nameservers(Zone $zone): array
    {
        foreach ($this->backends->get($zone->backendId)->recordSets($zone->remote) as $set) {
            if ($set->type === 'NS' && $set->name === $zone->name) {
                return array_map(static fn (Record $record): string => $record->content, $set->records);
            }
        }

        return [];
    }

    /**
     * Creates the zone, or fills the one that an earlier try with the same owner could only create:
     * where the provider makes the nameservers, the records take a second request.
     *
     * @param RecordSet[] $sets
     */
    private function make(string $name, int $backendId, array $sets, Owner $owner): RemoteZone
    {
        $there = $this->find($name);
        if ($there === null) {
            return $this->put($name, $backendId, $sets, $owner);
        }
        $backend = $this->backends->get($there->backendId);
        $can = $backend->capabilities();
        $unfinished = $can->assignsNameservers && $there->backendId === $backendId
            && $this->ownership->backendId($name) === $backendId && (string) $this->ownership->of($name) === (string) $owner
            && !array_filter($backend->recordSets($there->remote), static fn (RecordSet $set): bool => !$can->fixed($set->name, $set->type, $name));
        if (!$unfinished) {
            throw new ZoneExists("The zone $name exists already");
        }
        $backend->apply($there->remote, self::holdable($can, $name, $sets));

        return $there->remote;
    }

    /**
     * Without the records that the backend cannot have.
     *
     * @param RecordSet[] $sets
     * @return list<RecordSet>
     */
    private static function holdable(Capabilities $can, string $zone, array $sets): array
    {
        return array_values(array_filter(array_map(
            static fn (RecordSet $set): RecordSet => new RecordSet($set->name, $set->type, $set->ttl, array_filter($set->records, static fn (Record $record): bool => $can->holds($record, $zone))),
            $sets
        ), static fn (RecordSet $set): bool => $set->records !== []));
    }

    /**
     * The owner is noted first: if the answer of the backend is lost, the zone is not left without one.
     * Records that the backend cannot have are left out.
     *
     * @param RecordSet[] $sets
     */
    private function put(string $name, int $backendId, array $sets, Owner $owner): RemoteZone
    {
        $backend = $this->backends->get($backendId);
        $sets = self::holdable($backend->capabilities(), $name, $sets);
        $this->ownership->assign($name, $backendId, $owner);
        try {
            return $backend->createZone($name, $sets);
        } catch (BackendUnavailable $e) {
            // it may have been created; if that cannot be asked either, the owner stays noted
            $remote = $backend->findZone($name);
            if ($remote !== null) {
                // perhaps without its records, where that takes a second request
                $backend->apply($remote, $sets);

                return $remote;
            }
            // a zone that was just created may not be listed yet
            if (!$e instanceof ZoneIncomplete) {
                $this->ownership->forget($name);
            }
            throw $e;
        } catch (\Throwable $e) {
            $this->ownership->forget($name);
            throw $e;
        }
    }

    /**
     * @param Record[] $records
     * @return list<Record> SOA, and NS unless the records have their own
     */
    private function basicRecords(string $name, int $backendId, array $records): array
    {
        if ($this->backends->get($backendId)->capabilities()->assignsNameservers) {
            return [];
        }
        $nameservers = $this->backends->nameservers($backendId);
        $own = array_filter($records, static fn (Record $record): bool => $record->type === 'NS' && $record->name === $name);
        $primary = $nameservers[0] ?? (reset($own) ?: null)?->content;
        if ($primary === null) {
            throw new ValidationException('NS_REQUIRED', 'The DNS backend has no nameservers set', 'zone');
        }
        $ttl = $this->settings->int('default_ttl');

        return [
            Record::stored($name, 'SOA', $this->settings->soa($name, $primary), $ttl),
            ...($own ? [] : array_map(static fn (string $ns): Record => Record::of($name, 'NS', $ns, $ttl), $nameservers)),
        ];
    }

    /** @param Record[] $records */
    private function checkTypes(int $backendId, string $name, array $records): void
    {
        $can = $this->backends->get($backendId)->capabilities();
        $sets = array_filter(RecordSet::group($records), static fn (RecordSet $set): bool => !$can->fixed($set->name, $set->type, $name));
        RecordRules::supported($can, $name, $sets);
    }

    /**
     * @param Record[] $records
     * @return list<string>
     */
    private static function lines(array $records): array
    {
        return array_values(array_map(static fn (Record $record): string => $record->line(), $records));
    }
}

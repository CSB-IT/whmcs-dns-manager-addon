<?php

namespace DnsManager;

use DnsManager\Exception\DnsException;
use WHMCS\Database\Capsule;

/** Copies of deleted zones, erased after the "Keep deleted zones" days. */
final class Snapshots
{
    public function __construct(private readonly Settings $settings, private readonly Ownership $ownership)
    {
    }

    /**
     * @param RecordSet[] $sets
     * @return int|null the id, or null when the settings say to keep nothing
     */
    public function take(Zone $zone, array $sets, string $reason): ?int
    {
        $days = $this->settings->int('snapshot_days');
        if ($days === 0) {
            return null;
        }
        $rows = [];
        foreach ($sets as $set) {
            foreach ($set->records as $record) {
                $rows[] = [$record->name, $record->type, $record->presentation(), $record->ttl, $record->disabled];
            }
        }
        $owner = $this->ownership->of($zone->name);

        return (int) Capsule::table(Schema::SNAPSHOTS)->insertGetId([
            'zone' => $zone->name,
            'backend_id' => $zone->backendId,
            'owner_type' => $owner->type,
            'owner_id' => $owner->id,
            'records' => json_encode($rows, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
            'reason' => mb_substr($reason, 0, 100),
            'created_at' => time(),
            'expires_at' => time() + $days * 86400,
        ]);
    }

    public function get(int $id): Snapshot
    {
        $row = Capsule::table(Schema::SNAPSHOTS)->where('id', $id)->where('expires_at', '>', time())->first();
        if (!$row) {
            throw new DnsException("There is no copy #$id of a deleted zone");
        }
        $records = array_map(static fn (array $r): Record => Record::stored(...$r), json_decode($row->records, true, 512, JSON_THROW_ON_ERROR));

        return new Snapshot(
            (int) $row->id,
            $row->zone,
            (int) $row->backend_id,
            Owner::fromRow($row),
            array_values(RecordSet::group($records)),
            $row->reason,
            (int) $row->created_at,
            (int) $row->expires_at
        );
    }

    /** Erases the expired copies; for the cron. Returns their number. */
    public function purge(): int
    {
        return Capsule::table(Schema::SNAPSHOTS)->where('expires_at', '<=', time())->delete();
    }
}

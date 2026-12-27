<?php

namespace DnsManager;

/** The kept copy of a deleted zone. */
final class Snapshot
{
    /** @param list<RecordSet> $sets */
    public function __construct(
        public readonly int $id,
        public readonly string $zone,
        public readonly int $backendId,
        public readonly Owner $owner,
        public readonly array $sets,
        public readonly string $reason,
        public readonly int $createdAt,
        public readonly int $expiresAt,
    ) {
    }
}

<?php

namespace DnsManager;

/** What Records::ensure() did with each record. */
final class EnsureResult
{
    /**
     * @param list<Record> $added
     * @param list<Record> $present was there already
     * @param list<array{record: Record, reason: string}> $conflicts not added
     */
    public function __construct(
        public readonly array $added,
        public readonly array $present,
        public readonly array $conflicts,
    ) {
    }
}

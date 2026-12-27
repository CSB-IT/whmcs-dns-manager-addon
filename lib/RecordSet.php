<?php

namespace DnsManager;

/**
 * All records of one name and type, which share one TTL. This is the unit the backends write:
 * PowerDNS, Route 53 and RFC 2136 work this way, and a record based API can be given the difference.
 */
final class RecordSet
{
    /** @var list<Record> */
    public readonly array $records;

    /** @param Record[] $records of this name and type; none: the set is to be deleted */
    public function __construct(
        public readonly string $name,
        public readonly string $type,
        public readonly int $ttl,
        array $records,
    ) {
        $this->records = array_values(array_map(static fn (Record $record): Record => $record->withTtl($ttl), $records));
    }

    /**
     * @param iterable<Record> $records
     * @return array<string, self> by key(); the TTL of a set is that of its last record
     */
    public static function group(iterable $records): array
    {
        $sets = [];
        foreach ($records as $record) {
            $sets[self::key($record->name, $record->type)][$record->id()] = $record;
        }

        return array_map(static function (array $set): self {
            $last = end($set);

            return new self($last->name, $last->type, $last->ttl, $set);
        }, $sets);
    }

    public static function key(string $name, string $type): string
    {
        return $name . ' ' . $type;
    }
}

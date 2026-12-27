<?php

namespace DnsManager;

use DnsManager\Exception\RecordNotFound;
use DnsManager\Exception\ValidationException;

/** The records of a zone while a change is worked out; knows which sets differ from the zone. */
final class RecordList
{
    /** @var array<string, RecordSet> */
    private array $before = [];

    /** @var array<string, RecordSet> the present state of the sets that were touched */
    private array $touched = [];

    /** @param RecordSet[] $sets */
    public function __construct(array $sets)
    {
        foreach ($sets as $set) {
            $this->before[RecordSet::key($set->name, $set->type)] = $set;
        }
    }

    /** @return list<Record> */
    public function all(): array
    {
        return array_merge(...array_values(array_map(static fn (RecordSet $set): array => $set->records, $this->touched + $this->before)));
    }

    /** @return list<Record> */
    public function named(string $name): array
    {
        $records = [];
        foreach ($this->touched + $this->before as $set) {
            if ($set->name === $name) {
                array_push($records, ...$set->records);
            }
        }

        return $records;
    }

    /** @return list<Record> */
    public function ofSet(string $name, string $type): array
    {
        return $this->set($name, $type)?->records ?? [];
    }

    public function has(Record $record): bool
    {
        foreach ($this->ofSet($record->name, $record->type) as $other) {
            if ($other->equals($record) && !$other->disabled) {
                return true;
            }
        }

        return false;
    }

    public function byId(string $id): Record
    {
        foreach ($this->touched + $this->before as $set) {
            foreach ($set->records as $record) {
                if ($record->id() === $id) {
                    return $record;
                }
            }
        }

        throw new RecordNotFound('The record is not in the zone any more, it may have been changed in the meantime');
    }

    /** The set takes the TTL of the new record, unless $keepTtl and it has records already. */
    public function add(Record $record, bool $keepTtl = false): void
    {
        $set = $this->set($record->name, $record->type);
        $ttl = $keepTtl && $set?->records ? $set->ttl : $record->ttl;
        $others = array_filter($set?->records ?? [], static fn (Record $other): bool => !$other->equals($record));
        $this->touch(new RecordSet($record->name, $record->type, $ttl, [...$others, $record]));
    }

    public function remove(Record $record): void
    {
        if (!in_array($record->type, Rdata::TYPES, true)) {
            throw new ValidationException('INVALID_TYPE', "Records of the type {$record->type} cannot be edited", 'type');
        }
        $set = $this->set($record->name, $record->type);
        $this->touch(new RecordSet($record->name, $record->type, $set->ttl, array_filter(
            $set->records,
            static fn (Record $other): bool => !$other->equals($record)
        )));
    }

    /** @return list<RecordSet> */
    public function changedSets(): array
    {
        return array_values(array_filter(
            $this->touched,
            fn (RecordSet $set, string $key): bool => self::lines($set) !== self::lines($this->before[$key] ?? null),
            ARRAY_FILTER_USE_BOTH
        ));
    }

    /** @return array{removed: list<string>, added: list<string>} as zone file lines */
    public function difference(): array
    {
        $before = $after = [];
        foreach ($this->touched as $key => $set) {
            array_push($before, ...self::lines($this->before[$key] ?? null));
            array_push($after, ...self::lines($set));
        }

        return ['removed' => array_values(array_diff($before, $after)), 'added' => array_values(array_diff($after, $before))];
    }

    private function set(string $name, string $type): ?RecordSet
    {
        $key = RecordSet::key($name, $type);

        return $this->touched[$key] ?? $this->before[$key] ?? null;
    }

    private function touch(RecordSet $set): void
    {
        $this->touched[RecordSet::key($set->name, $set->type)] = $set;
    }

    /** @return list<string> sorted, as the order in a set means nothing */
    private static function lines(?RecordSet $set): array
    {
        $lines = array_map(static fn (Record $record): string => ($record->disabled ? '; disabled: ' : '') . $record->line(), $set?->records ?? []);
        sort($lines);

        return $lines;
    }
}

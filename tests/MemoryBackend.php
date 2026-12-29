<?php

use DnsManager\Backend\Backend;
use DnsManager\Backend\Capabilities;
use DnsManager\Backend\RemoteZone;
use DnsManager\Exception\BackendUnavailable;
use DnsManager\Exception\ZoneExists;
use DnsManager\Exception\ZoneNotFound;
use DnsManager\Rdata;
use DnsManager\RecordSet;

/** A backend in memory, which can be told to be down. It has no DNSSEC. */
final class MemoryBackend implements Backend
{
    /** @var array<string, array<string, RecordSet>> */
    public array $data = [];
    public bool $down = false;
    /** Creates the zone, but then says it did not answer; with $downAfter it stays away. */
    public bool $loseAnswer = false;
    public bool $downAfter = false;
    public ?Closure $onCreate = null;
    public ?Closure $onDelete = null;
    public int $writes = 0;
    public int $asked = 0;

    /** Something else than what PowerDNS can do */
    public ?Capabilities $can = null;

    public static function label(): string
    {
        return 'Memory';
    }

    public static function fields(): array
    {
        return [];
    }

    public function capabilities(): Capabilities
    {
        return $this->can ?? new Capabilities(Rdata::TYPES, dnssec: false, assignsNameservers: false, immediate: true);
    }

    public function findZone(string $name): ?RemoteZone
    {
        $this->check();

        return isset($this->data[$name]) ? new RemoteZone($name, "id-$name") : null;
    }

    public function zones(): array
    {
        $this->check();

        return array_map(static fn (string $name): RemoteZone => new RemoteZone($name, "id-$name"), array_keys($this->data));
    }

    public function createZone(string $name, array $sets): RemoteZone
    {
        $this->check();
        if (isset($this->data[$name])) {
            throw new ZoneExists($name);
        }
        if ($this->onCreate) {
            ($this->onCreate)();
        }
        $this->data[$name] = [];
        $this->write($name, $sets);
        if ($this->loseAnswer) {
            $this->down = $this->downAfter;
            throw new BackendUnavailable('No answer');
        }

        return new RemoteZone($name, "id-$name");
    }

    public function deleteZone(RemoteZone $zone): void
    {
        $this->check();
        unset($this->data[$zone->name]);
        if ($this->onDelete) {
            ($this->onDelete)();
        }
    }

    public function recordSets(RemoteZone $zone): array
    {
        $this->check();

        return array_values($this->data[$zone->name] ?? throw new ZoneNotFound($zone->name));
    }

    public function apply(RemoteZone $zone, array $sets): void
    {
        $this->recordSets($zone);
        $this->write($zone->name, $sets);
    }

    public function adoptZone(RemoteZone $zone): void
    {
        $this->recordSets($zone);
    }

    public function check(): void
    {
        $this->asked++;
        if ($this->down) {
            throw new BackendUnavailable('down');
        }
    }

    /** @param RecordSet[] $sets */
    private function write(string $name, array $sets): void
    {
        $this->writes++;
        foreach ($sets as $set) {
            $key = RecordSet::key($set->name, $set->type);
            unset($this->data[$name][$key]);
            if ($set->records) {
                $this->data[$name][$key] = $set;
            }
        }
    }
}

<?php

namespace DnsManager;

use DnsManager\Exception\DnsException;
use WHMCS\Database\Capsule;

/**
 * Takes over which zone belongs to whom from SoluteDNS, whose tables have to be in the database
 * still. The zones themselves stay where they are: the backend must be the same PowerDNS. Settings
 * are not taken over. Can be repeated: zones with an owner are left alone.
 */
final class SoluteDnsImport
{
    private const TABLE = 'mod_solutedns_zones';

    public function __construct(private readonly Dns $dns)
    {
    }

    public static function possible(): bool
    {
        return Capsule::schema()->hasTable(self::TABLE);
    }

    /**
     * What would happen; changes nothing.
     *
     * @return array{ready: array<string, Owner>, ending: array<string, string>, hidden: list<string>, done: int, problems: array<string, string>, unknown: list<string>}
     *         ending: those of "ready" whose domain or service is over (its status): the automation will
     *         delete them; hidden: those of "ready" whose domain has "DNS Management" switched off, so the
     *         client will not see them; problems: zone => why it is not imported; unknown: zones on the backend nobody is assigned to
     */
    public function plan(): array
    {
        $zones = $this->zones();
        $assigned = Capsule::table(Schema::ZONES)->where('owner_type', '<>', Owner::NONE)->pluck('id', 'zone')->all();
        $domains = Capsule::table('tbldomains')->get(['id', 'userid', 'domain', 'status', 'dnsmanagement'])->keyBy('id');
        $services = Capsule::table('tblhosting')->get(['id', 'userid', 'domain', 'domainstatus as status'])->keyBy('id');
        $clients = array_flip(Capsule::table('tblclients')->pluck('id')->all());

        $lifecycle = new Lifecycle($this->dns);
        $plan = ['ready' => [], 'ending' => [], 'hidden' => [], 'done' => 0, 'problems' => [], 'unknown' => []];
        $seen = [];
        foreach (Capsule::table(self::TABLE)->orderBy('id')->get(['client_id', 'local_id', 'domain', 'type']) as $row) {
            $name = Name::tryZone((string) $row->domain) ?? Name::canonical((string) $row->domain);
            $seen[$name] = true;
            if (isset($assigned[$name])) {
                $plan['done']++;
                continue;
            }
            $owner = match ($row->type) {
                'd' => Owner::domain((int) $row->local_id),
                'p' => Owner::service((int) $row->local_id),
                default => Owner::client((int) $row->client_id),
            };
            $item = match ($owner->type) {
                Owner::DOMAIN => $domains[$owner->id] ?? null,
                Owner::SERVICE => $services[$owner->id] ?? null,
                default => null,
            };
            $lost = $owner->type !== Owner::CLIENT && $item === null ? "the $owner does not exist in WHMCS" : null;
            if ($lost !== null) {
                // deleted and added again: the name is still there, with another ID
                $others = array_filter(
                    $owner->type === Owner::DOMAIN ? $this->dns->ownership->domains($name) : $this->dns->ownership->services($name),
                    static fn (object $other): bool => !$lifecycle->isOver($other->status ?? $other->domainstatus)
                );
                usort($others, static fn (object $a, object $b): int => self::rank($b, (int) $row->client_id) <=> self::rank($a, (int) $row->client_id));
                if ($others) {
                    $found = $owner->type === Owner::DOMAIN ? Owner::domain((int) $others[0]->id) : Owner::service((int) $others[0]->id);
                    if ((int) $others[0]->userid === (int) $row->client_id) {
                        [$owner, $lost] = [$found, null];
                        $item = $owner->type === Owner::DOMAIN ? $domains[$owner->id] : $services[$owner->id];
                    } else {
                        $lost .= ", but client #{$others[0]->userid} has $name as $found; SoluteDNS has the zone at client #{$row->client_id}";
                    }
                }
            }
            $problem = match (true) {
                !isset($zones[$name]) => 'the DNS server has no such zone',
                $lost !== null => $lost,
                $item !== null && Name::tryZone((string) $item->domain) !== $name => "the $owner is now {$item->domain}",
                $item !== null && (int) $item->userid !== (int) $row->client_id => "SoluteDNS has it at client #{$row->client_id}, but the $owner belongs to client #{$item->userid}",
                !isset($clients[(int) $row->client_id]) => "client #{$row->client_id} does not exist",
                default => null,
            };
            if ($problem === null) {
                $plan['ready'][$name] = $owner;
                if ($item !== null && $lifecycle->isOver($item->status)) {
                    $plan['ending'][$name] = $item->status;
                } elseif ($owner->type === Owner::DOMAIN && !$item->dnsmanagement) {
                    $plan['hidden'][] = $name;
                }
            } else {
                $plan['problems'][$name] = $problem;
            }
        }
        $plan['unknown'] = array_values(array_filter(
            array_map('strval', array_keys($zones)),
            static fn (string $name): bool => !isset($seen[$name]) && !isset($assigned[$name])
        ));

        return $plan;
    }

    /**
     * Imports the zones that are ready, for at most $seconds.
     *
     * @return array{imported: int, left: int, errors: array<string, string>}
     */
    public function run(int $seconds = 20): array
    {
        $until = microtime(true) + $seconds;
        $zones = $this->zones();
        $result = ['imported' => 0, 'left' => 0, 'errors' => []];
        foreach ($this->plan()['ready'] as $name => $owner) {
            if (microtime(true) >= $until) {
                $result['left']++;
                continue;
            }
            try {
                $this->dns->zones->adopt($zones[$name], $owner, 'SoluteDNS import');
                $result['imported']++;
            } catch (DnsException $e) {
                $result['errors'][(string) $name] = $e->getMessage();
            }
        }

        return $result;
    }

    /** @return list<bool> Active ones first, then the client's own: an order does not count against somebody's Active domain */
    private static function rank(object $item, int $client): array
    {
        return [($item->status ?? $item->domainstatus) === 'Active', (int) $item->userid === $client];
    }

    /** @return array<string, Zone> by name, without those of providers: SoluteDNS wrote only to PowerDNS */
    private function zones(): array
    {
        $zones = [];
        foreach ($this->dns->zones->all() as $zone) {
            if (!$this->dns->backends->get($zone->backendId)->capabilities()->assignsNameservers) {
                $zones[$zone->name] = $zone;
            }
        }

        return $zones;
    }
}

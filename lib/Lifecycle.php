<?php

namespace DnsManager;

use WHMCS\Database\Capsule;

/** What the domains and services of WHMCS mean for their zones: which are over, and who comes next. */
final class Lifecycle
{
    public function __construct(private readonly Dns $dns, private readonly Templates $templates = new Templates())
    {
    }

    /** Why the zones of this owner are deleted by the next run, or null when they stay. */
    public function ending(Owner $owner): ?string
    {
        if ($owner->type !== Owner::DOMAIN && $owner->type !== Owner::SERVICE) {
            return null;
        }

        return $this->reason($this->item($owner));
    }

    public function isOver(string $status): bool
    {
        return in_array(strtolower($status), array_map('strtolower', $this->dns->settings->list('delete_statuses')), true);
    }

    /** @param object|null $item the domain or service, null when WHMCS has it no more */
    public function reason(?object $item): ?string
    {
        if ($item === null) {
            return $this->dns->settings->bool('delete_missing') ? 'deleted from WHMCS' : null;
        }

        return $this->isOver($item->status) ? $item->status : null;
    }

    /** An ordered domain or service may never come to be, and the name really be somebody else's. */
    public static function isOrdered(?object $item): bool
    {
        return str_starts_with((string) $item?->status, 'Pending');
    }

    /**
     * Who else could have the zone, the best first: a domain or service that is not over. Services
     * need a product with a template, unless they follow another service of the same client: such a
     * zone may have been made by another module. Active domains come first, then what is the client's own.
     *
     * @return list<array{owner: Owner, own: bool, active: bool, product: int}> active: an Active domain
     */
    public function heirs(string $zone, ?int $client, Owner $except): array
    {
        $heirs = [];
        $domains = $this->dns->ownership->domains($zone);
        $services = array_filter($this->dns->ownership->services($zone), fn (object $row): bool => $this->templates->has((int) $row->packageid)
            || ($except->type === Owner::SERVICE && (int) $row->userid === $client));
        foreach ([...$domains, ...$services] as $row) {
            $isDomain = isset($row->status);
            $status = $isDomain ? $row->status : $row->domainstatus;
            if ($this->isOver($status) || self::is($except, $isDomain ? Owner::DOMAIN : Owner::SERVICE, $row->id)) {
                continue;
            }
            $own = (int) $row->userid === $client;
            $heirs[] = [
                'owner' => $isDomain ? Owner::domain((int) $row->id) : Owner::service((int) $row->id),
                'own' => $own,
                'active' => $isDomain && $status === 'Active',
                'product' => $isDomain ? Templates::DEFAULT : (int) $row->packageid,
                'order' => [!($isDomain && $status === 'Active'), !$own, !$isDomain, $status !== 'Active'],
            ];
        }
        usort($heirs, static fn (array $a, array $b): int => $a['order'] <=> $b['order']);

        return $heirs;
    }

    public function item(Owner $owner): ?object
    {
        return $this->items([(object) ['owner_type' => $owner->type, 'owner_id' => $owner->id]])[$owner->type][$owner->id] ?? null;
    }

    private static function is(Owner $owner, string $type, int|string $id): bool
    {
        return $owner->type === $type && $owner->id === (int) $id;
    }

    /**
     * @param object[] $rows of the zones table
     * @return array<string, array<int, object>> by owner type and id, with "status"
     */
    public function items(array $rows): array
    {
        $found = [];
        foreach ([Owner::DOMAIN => ['tbldomains', 'status'], Owner::SERVICE => ['tblhosting', 'domainstatus as status']] as $type => [$table, $column]) {
            $ids = array_column(array_filter($rows, static fn (object $row): bool => $row->owner_type === $type), 'owner_id');
            foreach (array_chunk($ids, 1000) as $chunk) {
                foreach (Capsule::table($table)->whereIn('id', $chunk)->get(['id', $column]) as $item) {
                    $found[$type][(int) $item->id] = $item;
                }
            }
        }

        return $found;
    }
}

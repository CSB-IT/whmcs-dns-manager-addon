<?php

namespace DnsManager;

use WHMCS\Database\Capsule;

/** Which zone belongs to what in WHMCS. */
final class Ownership
{
    public function of(string $zone): Owner
    {
        $row = $this->row($zone);

        return $row ? Owner::fromRow($row) : Owner::none();
    }

    /** The backend the zone is assigned to, or null. */
    public function backendId(string $zone): ?int
    {
        $row = $this->row($zone);

        return $row ? (int) $row->backend_id : null;
    }

    /** Since when the module has had the zone in its care without a break, or null. */
    public function since(string $zone): ?int
    {
        $row = $this->row($zone);

        return $row ? (int) $row->created_at : null;
    }

    public function assign(string $zone, int $backendId, Owner $owner): void
    {
        $values = ['backend_id' => $backendId, 'owner_type' => $owner->type, 'owner_id' => $owner->id];
        if (!Capsule::table(Schema::ZONES)->where('zone', $zone)->exists()) {
            Capsule::table(Schema::ZONES)->insert(['zone' => $zone, 'created_at' => time()] + $values);
        } else {
            Capsule::table(Schema::ZONES)->where('zone', $zone)->update($values);
        }
    }

    /** @return list<string> the names of the zones assigned to somebody on this backend */
    public function zonesOn(int $backendId): array
    {
        return Capsule::table(Schema::ZONES)->where('backend_id', $backendId)->where('owner_type', '<>', Owner::NONE)->orderBy('zone')->pluck('zone')->all();
    }

    public function forget(string $zone): void
    {
        Capsule::table(Schema::ZONES)->where('zone', $zone)->delete();
    }

    /** The client who has the zone now, or null. */
    public function clientOf(string $zone): ?int
    {
        return $this->client($this->of($zone));
    }

    /** Read through the domain or service: those can move to another client. */
    public function client(Owner $owner): ?int
    {
        $client = match ($owner->type) {
            Owner::DOMAIN => Capsule::table('tbldomains')->where('id', $owner->id)->value('userid'),
            Owner::SERVICE => Capsule::table('tblhosting')->where('id', $owner->id)->value('userid'),
            Owner::CLIENT => $owner->id,
            default => null,
        };

        return $client ? (int) $client : null;
    }

    /**
     * Whether the client has the zone's name as an Active domain in WHMCS. The domain of a service
     * proves nothing, as the client types it in when ordering. Compared here and not in SQL: the
     * collation of tbldomains may take two different IDNs for the same.
     */
    public function hasActiveDomain(int $clientId, string $zone): bool
    {
        foreach (Capsule::table('tbldomains')->where('userid', $clientId)->where('status', 'Active')->pluck('domain') as $domain) {
            if (Name::tryZone((string) $domain) === $zone) {
                return true;
            }
        }

        return false;
    }

    /**
     * Who has the name, or else the nearest name above it, as an Active domain. If several clients
     * have it, $clientId comes first.
     *
     * @return array{client: int, domain: string}|null
     */
    public function activeHolder(string $zone, ?int $clientId): ?array
    {
        foreach (Name::zoneCandidates($zone) as $name) {
            $active = array_filter($this->domains($name), static fn (object $row): bool => $row->status === 'Active');
            $clients = array_map(static fn (object $row): int => (int) $row->userid, array_values($active));
            if ($clients) {
                return ['client' => in_array($clientId, $clients, true) ? $clientId : $clients[0], 'domain' => $name];
            }
        }

        return null;
    }

    /** Whether domains are sold below the name, e.g. co.uk. */
    public function isExtension(string $zone): bool
    {
        return Capsule::table('tbldomainpricing')->whereIn('extension', ['.' . $zone, '.' . Name::unicode($zone)])->exists();
    }

    /**
     * The zones of clients whose name, or one above it, is another client's Active domain. That can be
     * right (an agency has the service, its customer the domain), so it is for staff to look at.
     *
     * @return array<string, array{client: int, domain: string}> the client with the domain, by zone
     */
    public function disputed(): array
    {
        $active = [];
        foreach (Capsule::table('tbldomains')->where('status', 'Active')->get(['userid', 'domain']) as $row) {
            $active[Name::tryZone((string) $row->domain) ?? ''][] = (int) $row->userid;
        }
        $clients = [
            Owner::DOMAIN => Capsule::table('tbldomains')->pluck('userid', 'id')->all(),
            Owner::SERVICE => Capsule::table('tblhosting')->pluck('userid', 'id')->all(),
        ];
        $found = [];
        foreach (Capsule::table(Schema::ZONES)->where('owner_type', '<>', Owner::NONE)->orderBy('zone')->get() as $row) {
            $client = $row->owner_type === Owner::CLIENT ? (int) $row->owner_id : (int) ($clients[$row->owner_type][$row->owner_id] ?? 0);
            foreach (Name::zoneCandidates($row->zone) as $name) {
                if (isset($active[$name])) {
                    if ($client && !in_array($client, $active[$name], true)) {
                        $found[$row->zone] = ['client' => $active[$name][0], 'domain' => $name];
                    }
                    break;
                }
            }
        }

        return $found;
    }

    /**
     * The domains of WHMCS with exactly this name, whoever has them, newest first.
     *
     * @return list<object> id, userid, domain, status
     */
    public function domains(string $zone): array
    {
        return self::exactly($zone, 'tbldomains', ['id', 'userid', 'domain', 'status']);
    }

    /** @return list<object> id, userid, domain, domainstatus, packageid */
    public function services(string $zone): array
    {
        return self::exactly($zone, 'tblhosting', ['id', 'userid', 'domain', 'domainstatus', 'packageid']);
    }

    /** @return list<object> */
    private static function exactly(string $zone, string $table, array $columns): array
    {
        $names = array_values(array_unique([$zone, Name::unicode($zone)]));
        $rows = Capsule::table($table)->whereIn('domain', $names)->orderByDesc('id')->get($columns)->all();

        // the collation may be blind to accents: compare again
        return array_values(array_filter($rows, static fn (object $row): bool => Name::tryZone((string) $row->domain) === $zone));
    }

    private function row(string $zone): ?object
    {
        return Capsule::table(Schema::ZONES)->where('zone', $zone)->first();
    }
}

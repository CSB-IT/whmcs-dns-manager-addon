<?php

namespace DnsManager\Client;

use DnsManager\Dns;
use DnsManager\Lifecycle;
use DnsManager\Name;
use DnsManager\Owner;
use DnsManager\Schema;
use WHMCS\Authentication\CurrentUser;
use WHMCS\Database\Capsule;

/** Which zones a client may see and change. A domain needs "DNS Management" switched on in WHMCS. */
final class Access
{
    /** The permission of a user on a client account that lets them change DNS. */
    private const PERMISSION = 'managedomains';

    public function __construct(private readonly Dns $dns, private readonly int $clientId)
    {
    }

    /** Whether the user logged in may manage the domains of the account they are in. */
    public static function canManage(CurrentUser $current, int $clientId): bool
    {
        if ($current->isMasqueradingAdmin()) {
            return true;
        }
        $user = $current->user();
        // WHMCS's own checkContactPermission() is not defined on addon pages
        $link = $user ? Capsule::table('tblusers_clients')->where('auth_user_id', $user->id)->where('client_id', $clientId)->first() : null;

        return $link !== null && ($link->owner
            || in_array(self::PERMISSION, preg_split('/[^a-z_]+/i', (string) $link->permissions, -1, PREG_SPLIT_NO_EMPTY) ?: [], true));
    }

    /** @return list<string> the names of the client's zones */
    public function zones(): array
    {
        $zones = static fn (string $type) => Capsule::table(Schema::ZONES . ' as z')->where('z.owner_type', $type);
        $names = [
            ...$zones(Owner::DOMAIN)->join('tbldomains as d', 'd.id', '=', 'z.owner_id')->where('d.userid', $this->clientId)->where('d.dnsmanagement', 1)->pluck('z.zone')->all(),
            ...$zones(Owner::SERVICE)->join('tblhosting as h', 'h.id', '=', 'z.owner_id')->where('h.userid', $this->clientId)->pluck('z.zone')->all(),
            ...$zones(Owner::CLIENT)->where('z.owner_id', $this->clientId)->pluck('z.zone')->all(),
        ];
        sort($names);

        return $names;
    }

    public function mayEdit(string $zone): bool
    {
        $owner = $this->dns->ownership->of($zone);
        if ($this->dns->ownership->client($owner) !== $this->clientId) {
            return false;
        }

        return $owner->type !== Owner::DOMAIN || (bool) Capsule::table('tbldomains')->where('id', $owner->id)->value('dnsmanagement');
    }

    /** @return array<int, string> the zone names by domain id, for the client's domains nobody has a zone for */
    public function domainsWithoutZone(): array
    {
        $names = [];
        foreach (Capsule::table('tbldomains')->where('userid', $this->clientId)->where('dnsmanagement', 1)->orderBy('id')->get(['id', 'domain', 'status']) as $row) {
            $zone = $this->freeName($row);
            if ($zone !== null) {
                $names[(int) $row->id] = $zone;
            }
        }
        foreach (array_chunk($names, 1000) as $chunk) {
            $names = array_diff($names, Capsule::table(Schema::ZONES)->whereIn('zone', $chunk)->pluck('zone')->all());
        }
        asort($names);

        return array_unique($names);
    }

    /** The zone name of the client's domain, or null if the client cannot have a zone for it. */
    public function zoneName(int $domainId): ?string
    {
        $row = Capsule::table('tbldomains')->where('id', $domainId)->where('userid', $this->clientId)->where('dnsmanagement', 1)->first(['id', 'domain', 'status']);

        return $row ? $this->freeName($row) : null;
    }

    private function freeName(object $domain): ?string
    {
        return (new Lifecycle($this->dns))->isOver($domain->status) ? null : Name::tryZone((string) $domain->domain);
    }
}

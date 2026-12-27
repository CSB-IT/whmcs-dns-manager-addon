<?php

namespace DnsManager;

use DnsManager\Exception\BackendUnavailable;
use DnsManager\Exception\NameTaken;
use DnsManager\Exception\ValidationException;
use DnsManager\Exception\ZoneExists;
use WHMCS\Database\Capsule;

/** Keeps the zones in step with the domains and services of WHMCS. */
final class Automation
{
    /** Seconds to wait before the 2nd, 3rd... try of creating a zone; after the last one it is left to staff. */
    private const RETRY_DELAYS = [300, 900, 3600, 10800, 43200, 86400];

    private const SOURCE = 'automation';

    private readonly Lifecycle $lifecycle;

    /** Why the DNS server could not be reached: a client who orders many domains does not wait for each. */
    private ?string $down = null;

    public function __construct(private readonly Dns $dns, private readonly Templates $templates = new Templates())
    {
        $this->lifecycle = new Lifecycle($dns, $templates);
    }

    /**
     * Creates the zones of an order: for its domains, and for the products with a DNS template.
     *
     * @param int[] $serviceIds
     * @param int[] $domainIds
     */
    public function order(array $serviceIds, array $domainIds): void
    {
        if (!$this->dns->settings->bool('auto_create')) {
            return;
        }
        $names = [];
        foreach (Capsule::table('tbldomains')->whereIn('id', $domainIds)->get(['id', 'domain']) as $row) {
            $names[Name::tryZone((string) $row->domain) ?? '']['domain'] = (int) $row->id;
        }
        foreach (Capsule::table('tblhosting')->whereIn('id', $serviceIds)->get(['id', 'domain', 'packageid']) as $row) {
            $names[Name::tryZone((string) $row->domain) ?? '']['services'][(int) $row->id] = (int) $row->packageid;
        }
        unset($names['']);

        foreach ($names as $zone => $items) {
            $zone = (string) $zone;
            $services = $items['services'] ?? [];
            $withTemplate = array_filter($services, $this->templates->has(...));
            $domainId = $items['domain'] ?? null;
            if (!$withTemplate && ($domainId === null || ($services && $this->dns->settings->bool('skip_with_product')))) {
                continue;
            }
            $owner = $domainId !== null ? Owner::domain($domainId) : Owner::service((int) array_key_first($withTemplate));
            $this->create($zone, $owner, $withTemplate ? reset($withTemplate) : Templates::DEFAULT);
        }
    }

    /** Everything that is due; for each run of the WHMCS cron. */
    public function run(): void
    {
        $this->dns->lock->job('automation', function (): void {
            $this->retry();
            $this->sync();
            $this->dns->snapshots->purge();
        });
    }

    /**
     * Creates a zone with the records of the product's template, or of the default one. For staff: the
     * owner gets it even if the name is somebody else's.
     *
     * @throws ZoneExists
     */
    public function start(string $zone, Owner $owner, int $productId, string $source): Zone
    {
        return $this->dns->zones->create($zone, $this->templates->records($productId, $zone, $this->address($owner)), $owner, $source);
    }

    /**
     * The same for a client, who cannot take a name away from others.
     *
     * @throws ZoneExists
     * @throws NameTaken
     */
    public function startFor(string $zone, Owner $owner, int $productId, string $source): Zone
    {
        $client = $this->dns->ownership->client($owner) ?? throw new NameTaken("The $owner has no client");
        $refusal = $this->dns->zones->refusal($zone, $client);
        if ($refusal !== null) {
            throw new NameTaken("Client #$client cannot have the zone $zone: $refusal");
        }

        return $this->start($zone, $owner, $productId, $source);
    }

    /**
     * Brings a deleted zone back. If its domain or service is still over, the zone goes to another one
     * of the client, or to the client directly: otherwise the next run would delete it again.
     */
    public function restore(int $snapshotId, string $source): Zone
    {
        $snapshot = $this->dns->snapshots->get($snapshotId);
        $owner = $snapshot->owner;
        if ($this->lifecycle->ending($owner) !== null) {
            $client = $this->dns->ownership->client($owner);
            $heir = $client === null ? null : $this->lifecycle->heirs($snapshot->zone, $client, $owner)[0] ?? null;
            $owner = match (true) {
                $client === null => Owner::none(),
                $heir !== null && $heir['own'] => $heir['owner'],
                default => Owner::client($client),
            };
        }

        return $this->dns->zones->restore($snapshotId, $source, $owner);
    }

    /** The domain or service of this name that a new zone should belong to, or nobody. */
    public function ownerFor(string $zone): Owner
    {
        return $this->lifecycle->heirs($zone, null, Owner::none())[0]['owner'] ?? Owner::none();
    }

    /**
     * Deletes the zones whose domain or service is over, unless the client has another one of the
     * same name, or somebody has the name as an Active domain: then the zone goes to that one.
     *
     * @param Owner|null $only just the zones of this one, right after it was changed
     * @param bool $gone $only is about to be deleted from WHMCS
     */
    public function sync(?Owner $only = null, bool $gone = false): void
    {
        $query = Capsule::table(Schema::ZONES)->whereIn('owner_type', [Owner::DOMAIN, Owner::SERVICE]);
        if ($only !== null) {
            $query->where('owner_type', $only->type)->where('owner_id', $only->id);
        }
        $rows = $query->get();
        $status = $gone ? [] : $this->lifecycle->items($rows->all());
        $down = [];
        foreach ($rows as $row) {
            if (isset($down[$row->backend_id])) {
                continue;
            }
            $owner = Owner::fromRow($row);
            try {
                $item = $status[$owner->type][$owner->id] ?? null;
                if ($gone || $this->lifecycle->reason($item) !== null || Lifecycle::isOrdered($item)) {
                    $this->follow($row->zone, $owner, $gone);
                }
            } catch (BackendUnavailable $e) {
                // the other zones there would fail as well; the next cron run tries again
                $down[$row->backend_id] = true;
                logActivity("DNS Manager: the zones on the DNS server #{$row->backend_id} could not be checked: " . $e->getMessage());
            } catch (\Throwable $e) {
                logActivity("DNS Manager: the zone {$row->zone} could not be handled: " . $e->getMessage());
            }
        }
    }

    /**
     * Why the owner has to give the zone up, or null. Everything is read again: the list of zones that
     * sync() works on may be minutes old.
     */
    private function reason(string $zone, Owner $owner, bool $gone): ?string
    {
        if ((string) $this->dns->ownership->of($zone) !== (string) $owner) {
            return null;
        }
        $item = $this->lifecycle->item($owner);
        $over = $gone ? 'deleted from WHMCS' : $this->lifecycle->reason($item);
        if ($over !== null || !Lifecycle::isOrdered($item)) {
            return $over;
        }
        $client = $this->dns->ownership->client($owner);
        $holder = $this->dns->ownership->activeHolder($zone, $client);

        return $holder === null || $holder['client'] === $client ? null : "{$holder['domain']} is client #{$holder['client']}'s";
    }

    /** @param bool $gone the owner is being deleted from WHMCS, but still in its table */
    private function follow(string $zone, Owner $owner, bool $gone): void
    {
        $why = $this->reason($zone, $owner, $gone);
        if ($why === null) {
            return;
        }
        $found = $this->dns->zones->find($zone);
        if ($found === null) {
            $this->dns->ownership->forget($zone);
            logActivity("DNS Manager: the zone $zone was to be deleted ($owner: $why), but its DNS server does not have it");
            return;
        }
        $over = $gone || $this->lifecycle->ending($owner) !== null;
        $ordered = Lifecycle::isOrdered($this->lifecycle->item($owner));
        $heir = $this->lifecycle->heirs($zone, $this->dns->ownership->client($owner), $owner)[0] ?? null;
        // others do not get what was written into the zone of a mere order, and a mere order does not get what others wrote
        if ($heir && (($over && $heir['own']) || ($heir['active'] && !$ordered))) {
            $this->dns->zones->assign($found, $heir['owner'], self::SOURCE);
            $this->allow($heir['owner']);
            return;
        }
        if ($this->dns->zones->delete($found, "$owner: $why", self::SOURCE, fn (): bool => $this->reason($zone, $owner, $gone) !== null)) {
            logActivity("DNS Manager: the zone $zone was deleted ($owner: $why)");
            if ($heir && ($over || $heir['active'])) {
                $this->create($zone, $heir['owner'], $heir['product']);
            }
        }
    }

    /** Lets the client of a domain with a zone edit it. */
    private function allow(Owner $owner): void
    {
        if ($owner->type === Owner::DOMAIN && $this->dns->settings->bool('enable_dnsmanagement')) {
            Capsule::table('tbldomains')->where('id', $owner->id)->update(['dnsmanagement' => 1]);
        }
    }

    /** For an order, at once or in a later try. */
    private function create(string $zone, Owner $owner, int $productId, int $tries = 0): void
    {
        try {
            if ($this->down !== null) {
                throw new BackendUnavailable($this->down);
            }
            $this->startFor($zone, $owner, $productId, self::SOURCE);
        } catch (ZoneExists) {
            // the order gives no right to it, unless it is the client's own
            if ($this->dns->ownership->clientOf($zone) !== $this->dns->ownership->client($owner)) {
                logActivity("DNS Manager: $zone was ordered ($owner), but its zone exists already and is not the client's. It was left as it is.");
                return;
            }
        } catch (ValidationException | NameTaken $e) {
            logActivity("DNS Manager: the zone $zone was not created ($owner): " . $e->getMessage());
            return;
        } catch (\Throwable $e) {
            $this->down = $e instanceof BackendUnavailable ? $e->getMessage() : null;
            if (!$this->later($zone, $owner, $productId, $tries, $e->getMessage())) {
                return;
            }
        }
        // only with the order itself: who switches it off after that means it
        if ($tries === 0) {
            $this->allow($owner);
        }
    }

    /** @return bool whether it will be tried again */
    private function later(string $zone, Owner $owner, int $productId, int $tries, string $error): bool
    {
        $delay = self::RETRY_DELAYS[$tries] ?? null;
        if ($delay === null) {
            logActivity("DNS Manager: the zone $zone could not be created with its records, giving up. Do it by hand: $error");
            return false;
        }
        if (Capsule::table(Schema::JOBS)->where('zone', $zone)->exists()) {
            logActivity("DNS Manager: the zone $zone could not be created for the $owner, and is waiting to be created for an earlier order: $error");
            return false;
        }
        if ($tries === 0) {
            logActivity("DNS Manager: the zone $zone could not be created, trying again later: $error");
        }
        Capsule::table(Schema::JOBS)->insert([
            'zone' => $zone, 'owner_type' => $owner->type, 'owner_id' => $owner->id, 'product_id' => $productId,
            'tries' => $tries + 1, 'due_at' => time() + $delay, 'error' => mb_substr($error, 0, 1000),
        ]);

        return true;
    }

    private function retry(): void
    {
        foreach (Capsule::table(Schema::JOBS)->where('due_at', '<=', time())->orderBy('due_at')->get() as $job) {
            $owner = Owner::fromRow($job);
            $item = $this->lifecycle->item($owner);
            Capsule::table(Schema::JOBS)->where('id', $job->id)->delete();
            if ($item !== null && !$this->lifecycle->isOver($item->status)) {
                $this->create($job->zone, $owner, (int) $job->product_id, (int) $job->tries);
            }
        }
    }

    /** The {ip} of the templates: the service's own address, or that of its server. */
    private function address(Owner $owner): ?string
    {
        $service = $owner->type === Owner::DOMAIN ? $this->serviceOf($owner->id) : $owner->id;
        $row = in_array($owner->type, [Owner::DOMAIN, Owner::SERVICE], true)
            ? Capsule::table('tblhosting')->where('id', $service)->first(['dedicatedip', 'server']) : null;
        if (!$row) {
            return null;
        }

        return trim((string) $row->dedicatedip) ?: (Capsule::table('tblservers')->where('id', $row->server)->value('ipaddress') ?: null);
    }

    /** The client's service with the name of the domain, or 0. */
    private function serviceOf(int $domainId): int
    {
        $domain = Capsule::table('tbldomains')->where('id', $domainId)->first(['userid', 'domain']);
        $zone = $domain ? Name::tryZone((string) $domain->domain) : null;
        foreach ($zone === null ? [] : $this->dns->ownership->services($zone) as $service) {
            if ((int) $service->userid === (int) $domain->userid && !$this->lifecycle->isOver($service->domainstatus)) {
                return (int) $service->id;
            }
        }

        return 0;
    }
}

<?php

namespace DnsManager\Admin;

use DnsManager\Backend\Capabilities;
use DnsManager\Dns;
use DnsManager\Exception\ValidationException;
use DnsManager\Exception\ZoneNotFound;
use DnsManager\Html;
use DnsManager\Input;
use DnsManager\Lifecycle;
use DnsManager\Name;
use DnsManager\Owner;
use DnsManager\Zone;
use DnsManager\ZoneFile;
use DnsManager\ZoneImport;
use WHMCS\Database\Capsule;

/** One zone, on tabs: records, DNSSEC, zone file, owner and deletion. */
final class ZonePage extends Page
{
    private const TABS = ['records' => 'Records', 'dnssec' => 'DNSSEC', 'file' => 'Import / export', 'owner' => 'Owner and deletion'];

    public function post(string $action): array
    {
        $zone = $this->zone();
        $here = self::tab($zone, $this->current($zone));
        switch ($action) {
            case 'save':
                return [$this->editor($zone)->save(self::SOURCE), $here];
            case 'import':
                $result = ZoneImport::run(
                    $zone,
                    ZoneImport::posted(),
                    Input::post('mode'),
                    Input::post('ns') === '1' ? ZoneImport::NS_ALL : ZoneImport::NS_SUBDOMAINS,
                    $this->dns->settings->int('default_ttl'),
                    self::SOURCE
                );

                return ["{$result['imported']} record(s) imported" . ($result['skipped'] ? ", {$result['skipped']} skipped (NS records of the zone, or what the DNS server does not support)." : '.'), self::tab($zone, 'records')];
            case 'assign':
                $owner = $this->chosenOwner();
                $this->dns->zones->adopt($zone, $owner, self::SOURCE);

                return ["The zone now belongs to: $owner.", $here];
            case 'dnssec_on':
                Dns::enableDnssec($zone, self::SOURCE);

                return ['The zone is signed.', $here];
            case 'dnssec_off':
                Dns::disableDnssec($zone, self::SOURCE);

                return ['The zone is not signed any more.', $here];
            case 'delete':
                $this->dns->zones->delete($zone, 'deleted by staff', self::SOURCE);

                return ["The zone {$zone->name} was deleted.", ['zones']];
        }

        return parent::post($action);
    }

    public function show(): void
    {
        $zone = $this->zone();
        if (!Input::isPost() && Input::get('export') === '1') {
            ZoneFile::download($zone->name, $this->dns->zones->export($zone));
        }
        $tab = $this->current($zone);
        $url = self::tab($zone, $tab);
        $owner = $this->dns->ownership->of($zone->name);
        $links = new Owners([$owner]);
        echo '<h2>' . Html::e(Name::unicode($zone->name)) . '</h2><p>Belongs to: ' . $links->item($owner) . ' ' . $links->client($owner) . '</p>';
        $ending = (new Lifecycle($this->dns))->ending($owner);
        if ($ending !== null) {
            echo '<div class="errorbox">' . Html::e("The automation will delete this zone with its next run ($owner: $ending), unless another domain or service has the name. Assign it to the client to keep it.") . '</div>';
        }

        if ($this->backend($zone)->assignsNameservers) {
            echo self::info('The DNS provider picked the nameservers of this zone. The domain has to use exactly these: ' . implode(', ', $this->dns->zones->nameservers($zone)));
        }

        echo '<ul class="nav nav-tabs" style="margin:15px 0">';
        foreach ($this->tabs($zone) as $key => $title) {
            echo '<li' . ($key === $tab ? ' class="active"' : '') . '>' . $this->link($title, ...self::tab($zone, $key)) . '</li>';
        }
        echo '</ul>';
        match ($tab) {
            'records' => $this->records($zone, $url),
            'dnssec' => $this->dnssec($zone, $url),
            'file' => $this->zoneFile($zone, $url),
            'owner' => $this->owner($zone, $url),
        };
    }

    /** @return array<string, string> titles by key */
    private function tabs(Zone $zone): array
    {
        return $this->backend($zone)->dnssec ? self::TABS : array_diff_key(self::TABS, ['dnssec' => true]);
    }

    private function current(Zone $zone): string
    {
        $tab = Input::get('tab');

        return isset($this->tabs($zone)[$tab]) ? $tab : 'records';
    }

    /** @return array{0: string, 1: array} for url() */
    private static function tab(Zone $zone, string $tab): array
    {
        return ['zone', ['zone' => $zone->name, 'tab' => $tab]];
    }

    private function records(Zone $zone, array $url): void
    {
        echo $this->form($url, ['action' => 'save'], $this->editor($zone)->html(Input::isPost() && Input::post('action') === 'save'));
    }

    private function editor(Zone $zone): RecordEditor
    {
        return new RecordEditor($zone, $this->backend($zone), $this->dns->settings->int('default_ttl'));
    }

    private function zoneFile(Zone $zone, array $url): void
    {
        $again = Input::isPost() && Input::post('action') === 'import';
        echo self::textarea('export', $this->dns->zones->export($zone), 8, 'readonly aria-label="Zone file"');
        echo '<p style="margin-top:10px"><a class="btn btn-default" href="' . Html::e($this->url('zone', ['zone' => $zone->name, 'export' => '1'])) . '">Download zone file</a></p>';
        echo self::heading('Import zone file');
        echo $this->form($url, ['action' => 'import'], self::fields([
            'File' => '<input type="file" name="' . ZoneImport::FILE . '">',
            'Or paste it here' => self::textarea(ZoneImport::TEXT, $again ? Input::post(ZoneImport::TEXT) : '', 6, 'placeholder="www 3600 IN A 192.0.2.10" aria-label="Records to import"')
                . ' Names without a final dot are relative to the zone. The SOA record is ignored.',
            'Mode' => self::select('mode', [
                ZoneImport::MERGE => 'Merge: overwrite records of the same name and type, keep the others',
                ZoneImport::REPLACE => 'Replace: delete everything that is not in the file',
            ], $again ? Input::post('mode') : ZoneImport::MERGE),
        ] + ($this->backend($zone)->assignsNameservers ? [] : [
            'Nameservers' => '<label class="checkbox-inline"><input type="checkbox" name="ns" value="1"' . ($again && Input::post('ns') === '1' ? ' checked' : '') . '> Also take over the NS records of the zone itself</label>',
        ])) . self::submit('Import'), 'Import the records? With "Replace", everything that is not in the file is deleted.', upload: true);
    }

    private function backend(Zone $zone): Capabilities
    {
        return $this->dns->backends->get($zone->backendId)->capabilities();
    }

    private function zone(): Zone
    {
        $name = Input::get('zone');

        return $this->dns->zones->find($name) ?? throw new ZoneNotFound("The zone \"$name\" is not on the DNS server");
    }

    private function owner(Zone $zone, array $url): void
    {
        $options = [];
        foreach ($this->dns->ownership->domains($zone->name) as $row) {
            $options["domain:{$row->id}"] = "domain #{$row->id}, client #{$row->userid}, {$row->status}";
        }
        foreach ($this->dns->ownership->services($zone->name) as $row) {
            $options["service:{$row->id}"] = "service #{$row->id}, client #{$row->userid}, {$row->domainstatus}";
        }
        $options += ['client' => 'a client directly (give the ID):', 'none' => 'nobody'];
        $owner = $this->dns->ownership->of($zone->name);
        $now = in_array($owner->type, [Owner::DOMAIN, Owner::SERVICE], true) ? "{$owner->type}:{$owner->id}" : $owner->type;
        echo $this->form($url, ['action' => 'assign'], '<div class="form-inline">' . self::select('owner', $options, $now, 'aria-label="Owner"') . ' '
            . self::input('client', $owner->type === Owner::CLIENT ? (string) $owner->id : '', 'size="8" placeholder="Client ID"') . ' ' . self::submit('Assign', 'btn-default') . '</div>');

        echo self::heading('Delete zone');
        $days = $this->dns->settings->int('snapshot_days');
        echo $this->form($url, ['action' => 'delete'], self::info('The zone is taken off the DNS server at once. ' . ($days ? "A copy of its records is kept for $days days." : 'No copy is kept.')) . self::submit('Delete zone', 'btn-danger'), "Delete the zone {$zone->name}?");
    }

    private function chosenOwner(): Owner
    {
        [$type, $id] = explode(':', Input::post('owner')) + ['', ''];
        $id = $type === Owner::CLIENT ? trim(Input::post('client')) : $id;
        $owner = match ($type) {
            Owner::DOMAIN => Owner::domain((int) $id),
            Owner::SERVICE => Owner::service((int) $id),
            Owner::CLIENT => Owner::client((int) $id),
            Owner::NONE => Owner::none(),
            default => throw new ValidationException('INVALID_OWNER', 'Choose an owner', 'owner'),
        };
        $client = $this->dns->ownership->client($owner);
        if ($owner->type !== Owner::NONE && ($client === null || !Capsule::table('tblclients')->where('id', $client)->exists())) {
            throw new ValidationException('INVALID_OWNER', "WHMCS has no such $type", 'owner');
        }

        return $owner;
    }

    private function dnssec(Zone $zone, array $url): void
    {
        $status = Dns::dnssec($zone);
        if (!$status->enabled) {
            echo $this->form($url, ['action' => 'dnssec_on'], self::info('The zone is not signed.') . self::submit('Sign the zone', 'btn-default'));
            return;
        }
        echo self::fields([
            'DS' => '<code>' . implode('<br>', array_map(Html::e(...), $status->ds)) . '</code>',
            'DNSKEY' => '<code class="break">' . implode('<br>', array_map(static fn (array $key): string => Html::e($key['dnskey']), $status->keys)) . '</code>',
        ]);
        echo '<br>' . $this->form($url, ['action' => 'dnssec_off'], self::submit('Stop signing', 'btn-danger btn-sm'), 'Stop signing? While the registry has the DS record, the domain is unreachable for most of the Internet.');
    }
}

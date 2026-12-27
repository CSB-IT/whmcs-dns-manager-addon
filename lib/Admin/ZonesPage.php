<?php

namespace DnsManager\Admin;

use DnsManager\Html;
use DnsManager\Input;
use DnsManager\Name;
use DnsManager\Owner;
use DnsManager\Schema;
use DnsManager\Templates;
use WHMCS\Database\Capsule;

/** Every zone of the DNS servers, and the form for a new one. */
final class ZonesPage extends Page
{
    public function post(string $action): array
    {
        if ($action !== 'create') {
            return parent::post($action);
        }
        $name = Name::zone(Input::post('zone'));
        $owner = $this->automation->ownerFor($name);
        $this->automation->start($name, $owner, (int) Input::post('template'), self::SOURCE);

        return ["The zone $name was created. It belongs to: $owner.", ['zone', ['zone' => $name]]];
    }

    public function show(): void
    {
        $search = Input::get('q');
        $unassigned = Input::get('unassigned') === '1';
        $owners = [];
        foreach (Capsule::table(Schema::ZONES)->get(['zone', 'owner_type', 'owner_id']) as $row) {
            $owners[$row->zone] = Owner::fromRow($row);
        }
        $wanted = Name::canonical($search);
        $ascii = $search === '' ? '' : (Name::tryZone($search) ?? $wanted);
        $names = [];
        foreach ($this->dns->zones->all() as $zone) {
            if (($search === '' || str_contains($zone->name, $ascii) || str_contains(Name::unicode($zone->name), $wanted))
                && (!$unassigned || ($owners[$zone->name] ?? Owner::none())->type === Owner::NONE)) {
                $names[] = $zone->name;
            }
        }

        echo '<form method="get" action="addonmodules.php" class="form-inline" style="margin-bottom:10px"><input type="hidden" name="module" value="dnsmanager"><input type="hidden" name="view" value="zones">'
            . self::input('q', $search, 'placeholder="Domain name"')
            . ' <label class="checkbox-inline"><input type="checkbox" name="unassigned" value="1"' . ($unassigned ? ' checked' : '') . '> Without an owner</label> '
            . self::submit('Search', 'btn-default') . '</form>';

        $page = array_slice($names, (min(self::number(), max(1, (int) ceil(count($names) / self::PER_PAGE))) - 1) * self::PER_PAGE, self::PER_PAGE);
        $links = new Owners(array_map(static fn (string $name): Owner => $owners[$name] ?? Owner::none(), $page));
        echo self::table(['Zone', 'Belongs to', 'Client'], array_map(fn (string $name): array => [
            $this->link(Name::unicode($name), 'zone', ['zone' => $name]),
            $links->item($owners[$name] ?? Owner::none()),
            $links->client($owners[$name] ?? Owner::none()),
        ], $page), 'No zones found');
        echo $this->pager(count($names), 'zones', array_filter(['q' => $search, 'unassigned' => $unassigned ? '1' : '']));

        $this->disputed();

        echo self::heading('New zone');
        echo $this->form(['zones'], ['action' => 'create'], self::fields([
            'Domain name' => self::input('zone', Input::post('zone'), 'required'),
            'Template' => self::select('template', $this->templates(), Input::post('template')),
        ]) . self::info('The zone is given to the domain or service of this name, if there is one.') . self::submit('Create zone'));
    }

    private function disputed(): void
    {
        $disputed = $this->dns->ownership->disputed();
        if (!$disputed) {
            return;
        }
        echo self::heading('Name belongs to another client');
        echo self::info('Another client has the name of these zones, or the name above it, as an Active domain. That can be right, for example when an agency has the service and its customer the domain. If not, open the zone and assign it to the domain.');
        $holders = array_map(static fn (array $holder): Owner => Owner::client($holder['client']), $disputed);
        $links = new Owners(array_values($holders));
        echo self::table(['Zone', 'Active domain', 'Client with the domain'], array_map(fn (string|int $zone): array => [
            $this->link(Name::unicode((string) $zone), 'zone', ['zone' => (string) $zone]),
            Html::e(Name::unicode($disputed[$zone]['domain'])),
            $links->client($holders[$zone]),
        ], array_keys($disputed)));
    }

    /** @return array<int, string> */
    private function templates(): array
    {
        $ids = array_diff(array_keys((new Templates())->all()), [Templates::DEFAULT]);

        return [Templates::DEFAULT => 'Default'] + Capsule::table('tblproducts')->whereIn('id', $ids)->pluck('name', 'id')->map(Html::decode(...))->all();
    }
}

<?php

namespace DnsManager\Admin;

use DnsManager\Html;
use DnsManager\Owner;
use WHMCS\Database\Capsule;

/** Links to the owners of zones; reads the names of a page's worth of them at once. */
final class Owners
{
    /** @var array<string, array<int, object>> by owner type and id */
    private array $items = [];

    /** @var array<int, string> */
    private array $clients = [];

    /** @param Owner[] $owners */
    public function __construct(array $owners)
    {
        foreach ([Owner::DOMAIN => ['tbldomains', 'status'], Owner::SERVICE => ['tblhosting', 'domainstatus as status']] as $type => [$table, $status]) {
            $ids = array_map(static fn (Owner $o): int => $o->id, array_filter($owners, static fn (Owner $o): bool => $o->type === $type));
            $this->items[$type] = $ids ? Capsule::table($table)->whereIn('id', $ids)->get(['id', 'userid', 'domain', $status])->keyBy('id')->all() : [];
        }
        $clients = array_map(static fn (Owner $o): int => $o->id, array_filter($owners, static fn (Owner $o): bool => $o->type === Owner::CLIENT));
        foreach ($this->items as $items) {
            array_push($clients, ...array_map(static fn (object $item): int => (int) $item->userid, array_values($items)));
        }
        foreach ($clients ? Capsule::table('tblclients')->whereIn('id', array_unique($clients))->get(['id', 'firstname', 'lastname', 'companyname']) : [] as $client) {
            $name = trim("{$client->firstname} {$client->lastname}");
            $this->clients[(int) $client->id] = Html::decode($client->companyname !== '' && $client->companyname !== null ? "{$client->companyname} ($name)" : $name);
        }
    }

    /** The domain or service, HTML. */
    public function item(Owner $owner): string
    {
        if ($owner->type === Owner::NONE) {
            return '<span class="label label-warning">nobody</span>';
        }
        if ($owner->type === Owner::CLIENT) {
            return 'client';
        }
        $item = $this->items[$owner->type][$owner->id] ?? null;
        if ($item === null) {
            return '<span class="label label-danger">' . Html::e("$owner does not exist") . '</span>';
        }
        $url = $owner->type === Owner::DOMAIN ? "clientsdomains.php?userid={$item->userid}&domainid={$owner->id}" : "clientsservices.php?userid={$item->userid}&id={$owner->id}";

        return '<a href="' . Html::e($url) . '">' . Html::e((string) $owner) . '</a> ' . Html::e($item->status);
    }

    /** The client, HTML. */
    public function client(Owner $owner): string
    {
        $id = $owner->type === Owner::CLIENT ? $owner->id : (int) ($this->items[$owner->type][$owner->id]->userid ?? 0);
        if ($id === 0) {
            return '';
        }

        return isset($this->clients[$id])
            ? '<a href="clientssummary.php?userid=' . $id . '">' . Html::e($this->clients[$id]) . '</a>'
            : '<span class="label label-danger">client #' . $id . ' does not exist</span>';
    }
}

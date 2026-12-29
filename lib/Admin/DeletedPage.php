<?php

namespace DnsManager\Admin;

use DnsManager\Html;
use DnsManager\Input;
use DnsManager\Name;
use DnsManager\Owner;
use DnsManager\Schema;
use DnsManager\ZoneFile;
use WHMCS\Database\Capsule;

/** The kept copies of deleted zones, and the zones that could not be created yet. */
final class DeletedPage extends Page
{
    public function post(string $action): array
    {
        if ($action !== 'restore') {
            return parent::post($action);
        }
        $zone = $this->automation->restore((int) Input::post('id'), self::SOURCE);

        return ["The zone {$zone->name} was restored. It belongs to: {$this->dns->ownership->of($zone->name)}.", ['zone', ['zone' => $zone->name]]];
    }

    public function show(): void
    {
        if (!Input::isPost() && Input::get('export') !== '') {
            $copy = $this->dns->snapshots->get((int) Input::get('export'));
            ZoneFile::download($copy->zone, ZoneFile::write($copy->zone, $copy->sets));
        }
        echo self::info('Restoring brings back the records. DNSSEC has to be switched on again, and has new keys.');
        $query = Capsule::table(Schema::SNAPSHOTS)->where('expires_at', '>', time());
        $total = $query->count();
        $rows = $query->orderByDesc('id')->forPage(self::number(), self::PER_PAGE)->get()->all();
        $owners = array_map(Owner::fromRow(...), $rows);
        $links = new Owners($owners);
        echo self::table(['Zone', 'Belonged to', 'Client', 'Reason', 'Deleted', 'Kept until', ''], array_map(fn (object $row, Owner $owner): array => [
            Html::e(Name::unicode($row->zone)),
            $links->item($owner),
            $links->client($owner),
            Html::e($row->reason),
            self::time($row->created_at),
            self::time($row->expires_at),
            $this->form(['deleted'], ['action' => 'restore', 'id' => $row->id], self::submit('Restore', 'btn-default btn-xs')
                . ' <a class="btn btn-default btn-xs" href="' . Html::e($this->url('deleted', ['export' => $row->id])) . '">Export</a>'),
        ], $rows, $owners));
        echo $this->pager($total, 'deleted');

        $jobs = Capsule::table(Schema::JOBS)->orderBy('due_at')->get()->all();
        if ($jobs) {
            echo self::heading('Zones still to be created');
            echo self::table(['Zone', 'For', 'Tries', 'Next try', 'Error'], array_map(static fn (object $job): array => [
                Html::e(Name::unicode($job->zone)), Html::e((string) Owner::fromRow($job)), Html::e($job->tries), self::time($job->due_at), Html::e($job->error),
            ], $jobs));
        }
    }
}

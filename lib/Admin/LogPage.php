<?php

namespace DnsManager\Admin;

use DnsManager\Html;
use DnsManager\Input;
use DnsManager\Name;
use DnsManager\Schema;
use WHMCS\Database\Capsule;

/** Who changed what. */
final class LogPage extends Page
{
    public function show(): void
    {
        $search = trim(Input::get('q'));
        $zone = $search === '' ? '' : (Name::tryZone($search) ?? Name::canonical($search));
        $query = Capsule::table(Schema::AUDIT);
        if ($zone !== '') {
            $query->where('zone', $zone);
        }
        echo '<form method="get" action="addonmodules.php" class="form-inline" style="margin-bottom:10px"><input type="hidden" name="module" value="dnsmanager"><input type="hidden" name="view" value="log">'
            . self::input('q', $search, 'placeholder="Domain name"') . ' ' . self::submit('Search', 'btn-default') . '</form>';
        $total = $query->count();
        echo self::table(['Time', 'Zone', 'Change', 'Made by', 'Details'], $query->orderByDesc('id')->forPage(self::number(), self::PER_PAGE)->get()->map(fn (object $row): array => [
            self::time($row->created_at),
            $this->link(Name::unicode($row->zone), 'zone', ['zone' => $row->zone]),
            Html::e($row->action),
            Html::e("{$row->actor}, {$row->source}"),
            self::details((string) $row->details),
        ])->all());
        echo $this->pager($total, 'log', array_filter(['q' => $search]));
    }

    private static function details(string $json): string
    {
        $lines = [];
        foreach (json_decode($json, true) ?: [] as $name => $value) {
            foreach (is_array($value) ? $value : [$value] as $line) {
                $lines[] = Html::e("$name: " . (is_scalar($line) ? $line : json_encode($line)));
            }
        }

        return '<small>' . implode('<br>', $lines) . '</small>';
    }
}

<?php

namespace DnsManager\Admin;

use DnsManager\Exception\DnsException;
use DnsManager\Html;
use DnsManager\Name;
use DnsManager\SoluteDnsImport;

/** Which zone belongs to whom, from SoluteDNS. */
final class ImportPage extends Page
{
    public function post(string $action): array
    {
        if ($action !== 'run' || !SoluteDnsImport::possible()) {
            return parent::post($action);
        }
        $result = (new SoluteDnsImport($this->dns))->run();
        $message = "{$result['imported']} zone(s) imported.";
        if ($result['left']) {
            $message .= " {$result['left']} are left: press the button again.";
        }
        if ($result['errors']) {
            throw new DnsException($message . ' Errors: ' . implode('; ', array_map(static fn ($zone, $error): string => "$zone: $error", array_keys($result['errors']), $result['errors'])));
        }

        return [$message, ['import']];
    }

    public function show(): void
    {
        if (!SoluteDnsImport::possible()) {
            echo self::info('There are no SoluteDNS tables in the database.');
            return;
        }
        $plan = (new SoluteDnsImport($this->dns))->plan();
        echo self::info('Takes over which zone belongs to which domain, service or client. The records stay as they are on the DNS server, which must be the same one. Settings and templates are not taken over. SoluteDNS must not create or delete zones any more once this module does.');
        echo self::fields([
            'Imported already, or assigned here' => (string) $plan['done'],
            'Ready to import' => (string) count($plan['ready']),
            'Cannot be imported' => (string) count($plan['problems']),
            'On the DNS server, but not in SoluteDNS' => (string) count($plan['unknown']),
        ]);
        if ($plan['ready']) {
            echo '<br>' . $this->form(['import'], ['action' => 'run'], self::submit('Import ' . count($plan['ready']) . ' zone(s)'));
        }
        if ($plan['ending']) {
            echo self::heading('Will be deleted after the import');
            echo self::info('The domain or service of these zones is over, so the automation deletes them with its next run, unless another one has the name. Change "Delete zones of" in the settings of the module first if you do not want that.');
            echo $this->names($plan['ending'], 'Status');
        }
        if ($plan['hidden']) {
            echo self::heading('Not visible to the client');
            echo self::info('"DNS Management" is switched off for these domains in WHMCS. Their zones work, but the client cannot see or edit them until it is switched on.');
            echo $this->names(array_fill_keys($plan['hidden'], ''), '');
        }
        if ($plan['problems']) {
            echo self::heading('Cannot be imported');
            echo self::info('Open the zone and assign it by hand, if it is still needed.');
            echo $this->names($plan['problems'], 'Problem');
        }
        if ($plan['unknown']) {
            echo self::heading('Not in SoluteDNS');
            echo $this->names(array_fill_keys($plan['unknown'], ''), '');
        }
    }

    /** @param array<string, string> $texts by zone */
    private function names(array $texts, string $header): string
    {
        return self::table(['Zone', $header], array_map(
            fn (string|int $zone, string $text): array => [$this->link(Name::unicode((string) $zone), 'zone', ['zone' => $zone]), Html::e($text)],
            array_keys($texts),
            $texts
        ));
    }
}

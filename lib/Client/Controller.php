<?php

namespace DnsManager\Client;

use DnsManager\Automation;
use DnsManager\Dns;
use DnsManager\Exception\BackendUnavailable;
use DnsManager\Exception\DnsException;
use DnsManager\Exception\NameTaken;
use DnsManager\Exception\RecordNotFound;
use DnsManager\Exception\ValidationException;
use DnsManager\Exception\ZoneExists;
use DnsManager\Exception\ZoneNotFound;
use DnsManager\Input;
use DnsManager\Lang;
use DnsManager\Name;
use DnsManager\Owner;
use DnsManager\Record;
use DnsManager\RecordForm;
use DnsManager\Session;
use DnsManager\Templates;
use DnsManager\Zone;
use DnsManager\ZoneFile;
use DnsManager\ZoneImport;
use WHMCS\Authentication\CurrentUser;

/**
 * The client area page index.php?m=dnsmanager: the client's zones, and the editor of one of them.
 * Every request is checked against Access; a zone of somebody else looks like one that is not there.
 */
final class Controller
{
    private const URL = 'index.php?m=dnsmanager';
    private const SOURCE = 'client area';

    private readonly Session $session;
    private readonly Lang $lang;
    private readonly Dns $dns;
    private readonly Access $access;
    private string $error = '';

    /** @var array<string, string>|null the record form as it was sent, when it has to be corrected */
    private ?array $form = null;

    public static function dispatch(): array
    {
        return (new self())->handle();
    }

    public static function url(array $params = []): string
    {
        return self::URL . ($params ? '&' . http_build_query($params) : '');
    }

    private function __construct()
    {
        $this->session = new Session('client');
        $this->lang = Lang::current();
        $this->dns = Dns::instance();
    }

    private function handle(): array
    {
        try {
            $current = new CurrentUser();
            $clientId = (int) ($current->client()?->id ?? 0);
            if (!$clientId) {
                return $this->page('login');
            }
            if (!Access::canManage($current, $clientId)) {
                return $this->page('denied');
            }
            $this->access = new Access($this->dns, $clientId);

            return $this->route();
        } catch (\Throwable $e) {
            $this->error = $this->explain($e);

            return $this->page('error');
        }
    }

    private function route(): array
    {
        if (Input::isPost()) {
            $done = $this->post();
            if ($done !== null) {
                Session::redirect(self::url(['zone' => $done]));

                return $this->zone($done, false);
            }
        }
        $domainId = (int) Input::get('domainid');
        if ($domainId) {
            // from the domain's own page in WHMCS
            $name = $this->access->zoneName($domainId);
            if ($name !== null && $this->access->mayEdit($name)) {
                Session::redirect(self::url(['zone' => $name]));

                return $this->zone($name, false);
            }
            if ($name === null || !isset($this->access->domainsWithoutZone()[$domainId])) {
                $this->error = $this->lang->get($name === null ? 'error_no_zone' : 'error_zone_exists');
            }

            return $this->list($domainId);
        }
        $name = Input::isPost() ? Input::post('zone') : Input::get('zone');

        return $name === '' ? $this->list() : $this->zone($name, true);
    }

    /** @return string|null the zone that was changed, or null to show the page with $this->error */
    private function post(): ?string
    {
        if (!$this->session->check()) {
            $this->error = $this->lang->get('error_csrf');
            $this->form = Input::post('type') === '' ? null : RecordForm::posted();

            return null;
        }
        try {
            return Input::post('action') === 'create_zone' ? $this->createZone((int) Input::post('domainid')) : $this->change();
        } catch (DnsException $e) {
            $this->error = $this->explain($e);
            $this->form = Input::post('type') === '' ? null : RecordForm::posted();

            return null;
        }
    }

    private function createZone(int $domainId): string
    {
        $name = $this->access->zoneName($domainId);
        if ($name === null) {
            throw new ZoneNotFound('The client has no such domain');
        }
        (new Automation($this->dns))->startFor($name, Owner::domain($domainId), Templates::DEFAULT, self::SOURCE);
        $this->session->flash($this->lang->get('done_zone_created'));

        return $name;
    }

    private function change(): string
    {
        $zone = $this->find(Input::post('zone')) ?? throw new ZoneNotFound('The client has no such zone');
        $records = Dns::records($zone);
        switch (Input::post('action')) {
            case 'import':
                $result = ZoneImport::run(
                    $zone,
                    ZoneImport::posted(),
                    Input::post('mode'),
                    $this->locked('NS') ? ZoneImport::NS_NONE : ZoneImport::NS_SUBDOMAINS,
                    $this->dns->settings->int('default_ttl'),
                    self::SOURCE
                );
                $this->session->flash($this->lang->get('done_imported', ['count' => (string) $result['imported']])
                    . ($result['skipped'] ? ' ' . $this->lang->get('done_skipped', ['count' => (string) $result['skipped']]) : ''));

                return $zone->name;
            case 'add':
                $records->add([$this->record($zone)], self::SOURCE);
                $done = 'done_added';
                break;
            case 'edit':
                $this->unlocked($zone, [Input::post('id')]);
                $records->edit(Input::post('id'), $this->record($zone), self::SOURCE);
                $done = 'done_edited';
                break;
            case 'remove':
                $ids = Input::postList('ids');
                $this->unlocked($zone, $ids);
                $records->remove($ids, self::SOURCE);
                $done = match (count($ids)) {
                    0 => 'done_nothing',
                    1 => 'done_removed_one',
                    default => 'done_removed',
                };
                break;
            case 'dnssec_on':
            case 'dnssec_off':
                if (!$this->dns->settings->bool('client_dnssec')) {
                    throw new RecordNotFound('switched off');
                }
                $on = Input::post('action') === 'dnssec_on';
                $on ? Dns::enableDnssec($zone, self::SOURCE) : Dns::disableDnssec($zone, self::SOURCE);
                $done = $on ? 'done_dnssec_on' : 'done_dnssec_off';
                break;
            default:
                throw new RecordNotFound('unknown action');
        }
        $this->session->flash($this->lang->get($done));

        return $zone->name;
    }

    private function record(Zone $zone): Record
    {
        $record = RecordForm::read($zone->name, RecordForm::posted());

        return $this->locked($record->type) ? throw self::notEditable() : $record;
    }

    /** Whether clients can only look at records of this type. */
    private function locked(string $type): bool
    {
        return $type === 'NS' && !$this->dns->settings->bool('client_edit_ns');
    }

    /** @param string[] $ids of records that are to be changed or deleted */
    private function unlocked(Zone $zone, array $ids): void
    {
        foreach (Dns::records($zone)->all() as $record) {
            if ($this->locked($record->type) && in_array($record->id(), $ids, true)) {
                throw self::notEditable();
            }
        }
    }

    private static function notEditable(): ValidationException
    {
        return new ValidationException('INVALID_TYPE', 'Clients cannot edit records of this type', 'type');
    }

    /** The zone, if the client may edit it. */
    private function find(string $name): ?Zone
    {
        $name = Name::tryZone($name);

        return $name !== null && $this->access->mayEdit($name) ? $this->dns->zones->find($name) : null;
    }

    /** @param string|null $gone a zone that its server does not have (any more); the client's own is offered again */
    private function list(int $wanted = 0, ?string $gone = null): array
    {
        $names = static fn (string $name): array => ['name' => $name, 'label' => Name::unicode($name), 'url' => self::url(['zone' => $name])];
        $domains = $this->access->domainsWithoutZone();
        if ($gone !== null && $this->access->mayEdit($gone) && $this->dns->ownership->of($gone)->type === Owner::DOMAIN) {
            $wanted = $this->dns->ownership->of($gone)->id;
            $domains = $this->access->zoneName($wanted) === $gone ? [$wanted => $gone] + $domains : $domains;
        }
        $free = [];
        foreach ($domains as $id => $name) {
            $free[] = ['id' => $id, 'label' => Name::unicode($name), 'wanted' => $id === $wanted];
        }
        usort($free, static fn (array $a, array $b): int => $b['wanted'] <=> $a['wanted']);

        $zones = array_map($names, $this->access->zones());

        return $this->page('list', [
            'zones' => $zones,
            'filter' => count($zones) > 10,
            'free' => $free,
            'freeCount' => count($free),
            'freeOpen' => (bool) array_filter(array_column($free, 'wanted')),
            'nameservers' => $free ? implode(', ', $this->dns->backends->nameservers($this->dns->backends->defaultId())) : '',
        ]);
    }

    /** @param bool $asked whether the request may name a record to edit */
    private function zone(string $name, bool $asked): array
    {
        $zone = $this->find($name);
        if ($zone === null) {
            $this->error = $this->error ?: $this->lang->get('error_no_zone');

            return $this->list(gone: Name::tryZone($name));
        }
        if ($asked && !Input::isPost() && Input::get('export') === '1') {
            ZoneFile::download($zone->name, $this->dns->zones->export($zone));
        }
        $capabilities = $this->dns->backends->get($zone->backendId)->capabilities();
        $records = Dns::records($zone)->all();
        $nameservers = array_filter($records, static fn (Record $record): bool => $capabilities->fixed($record->name, $record->type, $zone->name) && $record->type === 'NS');
        $rows = array_map(
            fn (array $row): array => ['editable' => $row['editable'] && !$this->locked($row['type'])] + $row,
            RecordForm::rows($records, $zone->name, $capabilities)
        );
        $edit = $asked ? $this->editedRow($rows) : null;
        $form = $edit === null ? $this->form : null;
        $adding = $form !== null;
        $form ??= RecordForm::blank($this->dns->settings->int('default_ttl'));
        $types = array_filter(RecordForm::types($capabilities->types, []), fn (string $type): bool => !$this->locked($type));
        $dnssec = $capabilities->dnssec ? Dns::dnssec($zone) : null;

        return $this->page('zone', [
            'zone' => ['name' => $zone->name, 'label' => Name::unicode($zone->name)],
            'rows' => array_map(fn (array $row): array => $row + [
                'ttlLabel' => $this->lang->ttl((int) $row['ttl']),
                'editUrl' => self::url(['zone' => $zone->name, 'edit' => $row['id']]) . '#dnsmanagerRecords',
            ], $rows),
            'form' => $form,
            'adding' => $adding,
            'edit' => $edit,
            'blank' => ['id' => ''] + RecordForm::blank($this->dns->settings->int('default_ttl')), // for the script, which fills it
            'types' => array_values($types),
            'editTypes' => RecordForm::types($types, [$edit['type'] ?? '']),
            'help' => $this->typeHelp(),
            'zoneNameservers' => array_map(static fn (Record $record): string => $record->content, array_values($nameservers)),
            'ttls' => RecordForm::ttls([(int) $form['ttl']], $capabilities->maxTtl, $this->lang),
            'editTtls' => RecordForm::ttls([(int) ($edit['ttl'] ?? 0)], $capabilities->maxTtl, $this->lang),
            'exportUrl' => self::url(['zone' => $zone->name, 'export' => '1']),
            'import' => $asked && Input::isPost() && Input::post('action') === 'import' ? ['text' => Input::post(ZoneImport::TEXT), 'mode' => Input::post('mode')] : null,
            'fileField' => ZoneImport::FILE,
            'textField' => ZoneImport::TEXT,
            'withPriority' => RecordForm::WITH_PRIORITY,
            'dnssec' => $dnssec === null ? null : ['enabled' => $dnssec->enabled, 'ds' => $dnssec->ds, 'keys' => array_column($dnssec->keys, 'dnskey')],
            'dnssecSwitch' => $dnssec !== null && $this->dns->settings->bool('client_dnssec'),
        ]);
    }

    /**
     * The row that is edited, with what was typed after an error.
     *
     * @param list<array> $rows
     */
    private function editedRow(array $rows): ?array
    {
        if (Input::isPost()) {
            $id = Input::post('action') === 'edit' ? Input::post('id') : '';
        } else {
            $id = Input::get('edit');
        }
        if ($id === '') {
            return null;
        }
        $row = array_column($rows, null, 'id')[$id] ?? null;
        if ($row === null || !$row['editable']) {
            // changed or deleted since the list was shown; what was typed can still be added
            $this->error = $this->error ?: $this->lang->get('error_changed');

            return null;
        }

        return ['id' => $id] + ($this->form ?? $row);
    }

    /** @return array<string, string> */
    private function typeHelp(): array
    {
        $help = [];
        foreach (RecordForm::TYPES as $type) {
            $help[$type] = $this->lang->get('help_' . strtolower($type));
        }

        return $help;
    }

    private function explain(\Throwable $e): string
    {
        $key = match (true) {
            $e instanceof ValidationException => 'error_' . strtolower($e->reason),
            $e instanceof RecordNotFound => 'error_changed',
            $e instanceof ZoneExists => 'error_zone_exists',
            $e instanceof ZoneNotFound => 'error_no_zone',
            default => null,
        };
        if ($key !== null) {
            $line = $e instanceof ValidationException ? $e->inputLine : null;

            return ($line === null ? '' : $this->lang->get('error_import_line', ['line' => (string) $line]) . ' ') . $this->lang->get($key);
        }
        logActivity('DNS Manager: client area error: ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');

        return $this->lang->get(match (true) {
            $e instanceof DnsException && $e->partly => 'error_partly',
            $e instanceof BackendUnavailable => 'error_unavailable',
            $e instanceof NameTaken => 'error_name_taken',
            $e instanceof DnsException => 'error_rejected',
            default => 'error_page',
        });
    }

    private function page(string $mode, array $vars = []): array
    {
        $title = $this->lang->get('page_title');
        $breadcrumb = [self::url() => $title];
        if (isset($vars['zone'])) {
            $breadcrumb[self::url(['zone' => $vars['zone']['name']])] = $vars['zone']['label'];
        }

        return [
            'pagetitle' => $title,
            'breadcrumb' => $breadcrumb,
            'templatefile' => 'clientarea',
            'requirelogin' => true,
            'forcessl' => false,
            'vars' => $vars + [
                'mode' => $mode,
                'L' => $this->lang->all(),
                'error' => $this->error,
                'done' => $this->error === '' ? $this->session->takeFlash() : '',
                'url' => self::url(),
                'csrfField' => Session::FIELD,
                'csrf' => $this->session->token(),
            ],
        ];
    }
}

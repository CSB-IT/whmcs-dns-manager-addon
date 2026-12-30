<?php
/** Orders, cancellations, templates, zone files and the SoluteDNS import; part of run.php. */

use DnsManager\Automation;
use DnsManager\Dns;
use DnsManager\Exception\ValidationException;
use DnsManager\Lifecycle;
use DnsManager\Name;
use DnsManager\Owner;
use DnsManager\Record;
use DnsManager\RecordForm;
use DnsManager\Schema;
use DnsManager\Settings;
use DnsManager\SoluteDnsImport;
use DnsManager\Templates;
use DnsManager\ZoneFile;
use DnsManager\ZoneImport;
use WHMCS\Database\Capsule;

function domain(int $client, string $name, string $status = 'Pending', array $more = []): int
{
    return (int) Capsule::table('tbldomains')->insertGetId(['userid' => $client, 'domain' => $name, 'status' => $status] + $more);
}

function service(int $client, string $name, int $product, string $status = 'Pending', array $more = []): int
{
    return (int) Capsule::table('tblhosting')->insertGetId(['userid' => $client, 'domain' => $name, 'packageid' => $product, 'domainstatus' => $status] + $more);
}

/** Changes settings; the running instance is replaced, as after a new request. */
function settings(array $values): void
{
    foreach ($values as $key => $value) {
        Capsule::table('tbladdonmodules')->where('module', 'dnsmanager')->where('setting', $key)->delete();
        Capsule::table('tbladdonmodules')->insert(['module' => 'dnsmanager', 'setting' => $key, 'value' => $value]);
    }
    Dns::use(new Dns(Dns::instance()->backends, lock: Dns::instance()->lock));
}

function automation(): Automation
{
    return new Automation(Dns::instance());
}

/** "domain #1" or "none"; null when there is no zone. */
function owner(string $zone): ?string
{
    return Dns::zones()->find($zone) ? (string) Dns::ownership()->of(Name::zone($zone)) : null;
}

test('zone files are read back', function () {
    $text = <<<'ZONE'
        $ORIGIN example.com.
        $TTL 1h
        @   IN SOA ns1.example.net. hostmaster.example.com. (
                1 ; serial
                3600 900 604800 3600 )
            IN NS  ns1.example.net.
            300 IN NS ns2.example.net.
        www 5m  A 192.0.2.1 ; comment
            IN 600 AAAA 2001:db8::1
        mail    CNAME www
        @       MX 10 mail
        txt     TXT "a;b" "c \"d\""
        $ORIGIN sub.example.com.
        deep    IN A 192.0.2.2
        abs.example.com. A 192.0.2.3
        ZONE;
    $lines = array_map(static fn (Record $r): string => "{$r->name} {$r->ttl} {$r->type} {$r->content}", ZoneFile::read('example.com', $text));
    check('records', [
        'example.com 3600 NS ns1.example.net',
        'example.com 300 NS ns2.example.net',
        'www.example.com 300 A 192.0.2.1',
        'www.example.com 600 AAAA 2001:db8::1',
        'mail.example.com 3600 CNAME www.example.com',
        'example.com 3600 MX 10 mail.example.com',
        'txt.example.com 3600 TXT a;bc "d"',
        'deep.sub.example.com 3600 A 192.0.2.2',
        'abs.example.com 3600 A 192.0.2.3',
    ], $lines);
    foreach (['(' => 'INVALID_CONTENT', '@ TXT "x' => 'INVALID_CONTENT', '$INCLUDE x' => 'INVALID_CONTENT', '@ A 1.2.3' => 'INVALID_IPV4', '@ FOO x' => 'INVALID_TYPE', 'example.org. A 192.0.2.1' => 'NAME_NOT_IN_ZONE', "a A 192.0.2.1\na CNAME b" => 'CNAME_CONFLICT', '@' => 'INVALID_TYPE'] as $wrong => $reason) {
        fails($wrong, $reason, static fn () => ZoneFile::read('example.com', $wrong));
    }
    try {
        ZoneFile::read('example.com', "@ A 192.0.2.1\n\n@ A x");
    } catch (ValidationException $e) {
        check('line number', true, str_starts_with($e->getMessage(), 'Line 3: '));
    }

    [$one] = fresh();
    $zone = Dns::zones()->create('example.com', [
        Record::txt('example.com', "é \"q\" \\ ; ( \xff" . str_repeat('x', 300)), Record::of('_s._tcp.example.com', 'SRV', '1 2 3 host.example.net'),
        Record::of('example.com', 'CAA', '0 issue "ca.example"'), Record::of('*.example.com', 'A', '192.0.2.9'), Record::of('example.com', 'HTTPS', '1 . alpn=h2'),
    ]);
    $export = Dns::zones()->export($zone);
    $before = $one->data['example.com'];
    Dns::records($zone)->replace(ZoneFile::read('example.com', $export), 'x');
    check('export and import', $export, Dns::zones()->export($zone));
    Dns::records($zone)->replace([Record::a('example.com', '192.0.2.1')], 'x');
    check('replaced, nameservers kept', ['example.com A 192.0.2.1'], listing('example.com'));
    check('NS and SOA', [true, true], [$before['example.com NS'] == $one->data['example.com']['example.com NS'], isset($one->data['example.com']['example.com SOA'])]);
    Dns::records($zone)->replace([Record::of('example.com', 'NS', 'ns9.example.net')], 'x');
    check('other nameservers', ['ns9.example.net'], Dns::zones()->nameservers($zone));
    fails('all or nothing', 'CNAME_CONFLICT', static fn () => Dns::records($zone)->replace([Record::a('a.example.com', '192.0.2.1'), Record::cname('a.example.com', 'b.example.com')], 'x'));
});

test('zone files into an existing zone', function () {
    fresh();
    $zone = Dns::zones()->create('example.com', [
        Record::a('www.example.com', '192.0.2.1'), Record::a('www.example.com', '192.0.2.2'), Record::txt('www.example.com', 'x'),
        Record::cname('alias.example.com', 'www.example.com'), Record::of('sub.example.com', 'NS', 'ns.example.org'),
    ]);
    $import = static fn (string $text, string $mode, int $ns = ZoneImport::NS_SUBDOMAINS): array => ZoneImport::run($zone, $text, $mode, $ns, 3600, 'x');
    $kept = ['sub.example.com NS ns.example.org', 'www.example.com TXT x'];

    check('merge', ['imported' => 2, 'skipped' => 3], $import("@ SOA a b 1 1 1 1 1\n@ NS ns.other.example\nwww A 192.0.2.9\nwww A 192.0.2.9\nalias A 192.0.2.8\nx RRSIG foo\n@ LOC 1", 'merge'));
    check('merged', ['alias.example.com A 192.0.2.8', $kept[0], 'www.example.com A 192.0.2.9', $kept[1]], listing('example.com'));
    $import('www CNAME alias', 'merge');
    check('a new CNAME wins', ['alias.example.com A 192.0.2.8', $kept[0], 'www.example.com CNAME alias.example.com'], listing('example.com'));
    fails('but not over a delegation', 'CNAME_CONFLICT', static fn () => $import('sub CNAME alias', 'merge'));

    check('without NS', ['imported' => 1, 'skipped' => 1], $import("new A 192.0.2.7\nother NS ns.example.org", 'replace', ZoneImport::NS_NONE));
    check('delegation kept', ['new.example.com A 192.0.2.7', $kept[0]], listing('example.com'));
    $import('new A 192.0.2.7', 'replace');
    check('replaced', ['new.example.com A 192.0.2.7'], listing('example.com'));
    check('nameservers never by themselves', ['ns1.example.net', 'ns2.example.net'], Dns::zones()->nameservers($zone));
    $import("@ NS ns9.example.net.\nnew A 192.0.2.7", 'merge', ZoneImport::NS_ALL);
    check('unless asked for', ['ns9.example.net'], Dns::zones()->nameservers($zone));

    foreach (['replace', 'merge'] as $mode) {
        fails("nothing to $mode", 'EMPTY_IMPORT', static fn () => $import("; nothing\n@ NS ns.other.example", $mode));
    }
    fails('unknown mode', 'INVALID_MODE', static fn () => $import('a A 192.0.2.1', ''));
    fails('one wrong line', 'INVALID_IPV4', static fn () => $import("ok A 192.0.2.1\nbad A x", 'replace'));
    check('changes nothing', ['new.example.com A 192.0.2.7'], listing('example.com'));
    check('BIND dump with the root as origin', 'a.example.com', ZoneFile::read('example.com', "\$ORIGIN .\n\$TTL 300\nexample.com IN SOA a. b. 1 1 1 1 1\na.example.com A 192.0.2.1")[0]->name);
});

test('default TTL', function () {
    fresh();
    foreach (['5' => 60, '9999999' => 604800, '300' => 300, '' => 3600] as $value => $ttl) {
        settings(['default_ttl' => (string) $value]);
        check("setting $value", $ttl, Dns::instance()->settings->int('default_ttl'));
    }
});

test('disabled records', function () {
    [$one] = fresh();
    $zone = Dns::zones()->create('example.com', [Record::a('on.example.com', '192.0.2.1')]);
    $off = Record::a('off.example.com', '192.0.2.2')->withDisabled(true);
    $one->data['example.com']['off.example.com A'] = new DnsManager\RecordSet('off.example.com', 'A', 3600, [$off]);
    $disabled = static fn (): array => array_values(array_map(static fn (Record $r): string => $r->content, array_filter(Dns::records($zone)->all(), static fn (Record $r): bool => $r->disabled)));
    Dns::records($zone)->edit($off->id(), Record::a('off.example.com', '192.0.2.3'), 'x');
    check('an edit does not enable them', ['192.0.2.3'], $disabled());
    ZoneImport::run($zone, Dns::zones()->export($zone), 'replace', ZoneImport::NS_ALL, 3600, 'x');
    check('an export and import keeps them', [['192.0.2.3'], 5], [$disabled(), count(Dns::records($zone)->all())]);
});

test('records as people enter them', function () {
    $read = static function (string $name, string $type, string $content, string $priority = '', string $ttl = '3600'): string {
        $r = RecordForm::read('example.com', compact('name', 'type', 'content', 'priority', 'ttl'));

        return "{$r->name} {$r->type} {$r->content}";
    };
    foreach (['www', 'WWW.example.com', 'www.example.com.'] as $name) {
        check($name, 'www.example.com A 192.0.2.1', $read($name, 'A', ' 192.0.2.1 '));
    }
    check('@', 'example.com CNAME www.example.org', $read('@', 'CNAME', 'www.example.org.'));
    check('empty name', 'example.com A 192.0.2.1', $read('', 'A', '192.0.2.1'));
    check('relative, looks like a domain', 'example.org.example.com A 192.0.2.1', $read('example.org', 'A', '192.0.2.1'));
    check('IDN', Name::record('árvíz.example.com') . ' A 192.0.2.1', $read('árvíz', 'A', '192.0.2.1'));
    check('content @', 'www.example.com CNAME example.com', $read('www', 'CNAME', '@'));
    check('MX', 'example.com MX 10 mail.example.net', $read('@', 'MX', 'mail.example.net', '10'));
    check('MX to itself', 'example.com MX 0 example.com', $read('@', 'MX', '@', '0'));
    check('SRV', '_sip._tcp.example.com SRV 5 0 5060 sip.example.net', $read('_sip._tcp', 'SRV', '0 5060 sip.example.net', '5'));
    fails('no priority', 'INVALID_NUMBER', static fn () => $read('@', 'MX', 'mail.example.net'));
    fails('empty MX', 'EMPTY_CONTENT', static fn () => $read('@', 'MX', ''));
    fails('TTL', 'INVALID_TTL', static fn () => $read('@', 'A', '192.0.2.1', '', '1h'));
    fails('TTL too low', 'INVALID_TTL', static fn () => $read('@', 'A', '192.0.2.1', '', '1'));
    fails('bare host', 'INVALID_HOST', static fn () => $read('@', 'MX', 'mail', '10'));
    check('no zone but a record', 'example.org.', RecordForm::fields(Record::a('example.org', '192.0.2.1'), 'example.com')['name']);

    // what an editor shows gives the same record when it is saved unchanged
    foreach ([
        Record::txt('example.com', 'v=spf1 -all'), Record::txt('example.com', "a\nb"), Record::txt('a.example.com', "\xff\xfe"),
        Record::stored('example.com', 'TXT', '"\"quoted\""', 60), Record::stored('example.com', 'TXT', '" spaces "', 60), Record::txt('example.com', 'árvíz "x" \\ y'),
        Record::mx('example.com', 10, 'mail.example.net'), Record::of('_s._tcp.example.com', 'SRV', '1 2 3 h.example.net'), Record::of('example.com', 'CAA', '0 issue "x.example"'),
        Record::of('*.árvíz.example.com', 'A', '192.0.2.1'), Record::of('example.com', 'HTTPS', '1 . alpn=h2'), Record::of('example.com', 'TLSA', '3 1 1 ' . str_repeat('ab', 32)),
    ] as $record) {
        $fields = RecordForm::fields($record, 'example.com');
        check('unchanged: ' . $fields['content'], $record->id(), RecordForm::read('example.com', $fields)->id());
    }
    $rows = RecordForm::rows([Record::a('b.example.com', '192.0.2.1'), Record::txt('example.com', 'x'), Record::of('example.com', 'NS', 'ns.example.net'), Record::stored('example.com', 'SOA', 'a. b. 1 1 1 1 1', 60)], 'example.com', (new MemoryBackend())->capabilities());
    check('order, no SOA', ['@ NS', '@ TXT', 'b A'], array_map(static fn (array $r): string => "{$r['name']} {$r['type']}", $rows));
});

test('templates', function () {
    fresh();
    $templates = new Templates();
    check('none', [], $templates->records(5, 'example.com'));
    $templates->save(0, "@ A {ip}\nwww.{domain} CNAME {domain}\n");
    $templates->save(5, "{domain} MX 10 mail.example.net\n{domain} TXT \"v=spf1 include:_spf.{domain} -all\"");
    check('has', [false, true, false], [$templates->has(0), $templates->has(5), $templates->has(6)]);
    $lines = static fn (array $records): array => array_map(static fn (Record $r): string => "{$r->name} {$r->type} {$r->content}", $records);
    check('product', ['example.com MX 10 mail.example.net', 'example.com TXT v=spf1 include:_spf.example.com -all'], $lines($templates->records(5, 'example.com')));
    check('default, with address', ['example.com A 192.0.2.7', 'www.example.com CNAME example.com'], $lines($templates->records(6, 'example.com', '192.0.2.7')));
    check('no address', ['www.example.com CNAME example.com'], $lines($templates->records(0, 'example.com', '')));
    fails('wrong record', 'INVALID_HOST', static fn () => $templates->save(5, '@ MX 10 mail'));
    fails('unsupported type', 'INVALID_TYPE', static fn () => $templates->save(5, '@ LUA A "x"'));
    fails('other domain', 'NAME_NOT_IN_ZONE', static fn () => $templates->save(5, 'example.org. A 192.0.2.1'));
    check('the old one stays', true, $templates->has(5));
    $templates->save(5, '');
    check('an empty template still creates the zone', true, $templates->has(5));
    $templates->delete(5);
    check('deleted', false, $templates->has(5));
});

test('orders create zones', function () {
    [$one] = fresh();
    $templates = new Templates();
    $templates->save(20, "@ MX 10 mail.example.net\n@ A {ip}");

    $id = domain(1, 'plain.com');
    automation()->order([], [$id]);
    check('domain alone', "domain #$id", owner('plain.com'));
    check('DNS management', 1, (int) Capsule::table('tbldomains')->where('id', $id)->value('dnsmanagement'));

    $id = domain(1, 'cpanel.com');
    automation()->order([service(1, 'cpanel.com', 5)], [$id]);
    check('with a product that has no template', null, owner('cpanel.com'));
    settings(['skip_with_product' => '']);
    automation()->order([service(1, 'cpanel.com', 5)], [$id]);
    check('unless switched off', "domain #$id", owner('cpanel.com'));

    $server = (int) Capsule::table('tblservers')->insertGetId(['ipaddress' => '192.0.2.5']);
    $id = domain(1, 'mail.com');
    automation()->order([service(1, 'mail.com', 20, more: ['server' => $server])], [$id]);
    check('with a product that has one', "domain #$id", owner('mail.com'));
    check('its records', ['mail.com A 192.0.2.5', 'mail.com MX 10 mail.example.net'], listing('mail.com'));

    $service = service(1, 'Only-Mail.com', 20, more: ['dedicatedip' => '192.0.2.6']);
    automation()->order([$service, service(1, 'not a domain', 20), service(1, '', 20)], []);
    check('product alone', "service #$service", owner('only-mail.com'));
    check('own address first', true, in_array('only-mail.com A 192.0.2.6', listing('only-mail.com'), true));
    check('other products', 4, count($one->data));

    // the client orders the domain of the mailbox service later
    $id = domain(1, 'only-mail.com');
    automation()->order([], [$id]);
    check('the zone stays with the service', "service #$service", owner('only-mail.com'));

    $theirs = domain(2, 'plain.com');
    automation()->order([service(2, 'plain.com', 20)], [$theirs]);
    check('a zone is not given to another client', 1, Dns::ownership()->clientOf('plain.com'));
    check('nor changed', [], listing('plain.com'));
    check('no DNS management either', 0, (int) Capsule::table('tbldomains')->where('id', $theirs)->value('dnsmanagement'));

    settings(['auto_create' => '']);
    automation()->order([], [domain(1, 'off.com')]);
    check('switched off', null, owner('off.com'));
});

test('a zone that could not be created is tried again', function () {
    [$one] = fresh();
    $id = domain(1, 'example.com');
    $one->down = true;
    automation()->order([], [$id]);
    $one->down = false;
    check('not yet', null, owner('example.com'));
    $job = Capsule::table(Schema::JOBS)->first();
    check('job', ['example.com', 1, true], [$job->zone, (int) $job->tries, $job->due_at > time()]);
    automation()->run();
    check('not due', null, owner('example.com'));
    Capsule::table(Schema::JOBS)->update(['due_at' => time()]);
    $one->down = true;
    automation()->run();
    $one->down = false;
    check('failed again', 2, (int) Capsule::table(Schema::JOBS)->value('tries'));
    Capsule::table(Schema::JOBS)->update(['due_at' => time()]);
    automation()->run();
    check('created', "domain #$id", owner('example.com'));
    check('done', 0, Capsule::table(Schema::JOBS)->count());

    $one->down = true;
    automation()->order([], [$gone = domain(1, 'cancelled.com'), domain(1, 'hopeless.com')]);
    Capsule::table('tbldomains')->where('id', $gone)->update(['status' => 'Cancelled']);
    for ($i = 0; $i < 7; $i++) {
        Capsule::table(Schema::JOBS)->update(['due_at' => time()]);
        automation()->run();
    }
    check('given up', 0, Capsule::table(Schema::JOBS)->count());
    check('reported', 1, count(array_filter($GLOBALS['activity'], static fn ($m) => str_contains($m, 'hopeless.com') && str_contains($m, 'by hand'))));
    $one->down = false;
    check('no zone for the cancelled one', null, owner('cancelled.com'));
});

test('zones go when their domain or service goes', function () {
    [$one] = fresh();
    (new Templates())->save(20, '');
    $ids = [];
    foreach (['Expired', 'Cancelled', 'Transferred Away', 'Fraud', 'Active', 'Grace', 'Redemption', 'Pending Transfer'] as $status) {
        $name = strtolower(str_replace(' ', '-', $status)) . '.com';
        Dns::zones()->create($name, owner: Owner::domain($ids[$status] = domain(1, $name, $status)));
    }
    Dns::zones()->create('terminated.com', owner: Owner::service(service(1, 'terminated.com', 20, 'Terminated')));
    Dns::zones()->create('suspended.com', owner: Owner::service(service(1, 'suspended.com', 20, 'Suspended')));
    Dns::zones()->create('client.com', owner: Owner::client(1));
    Dns::zones()->create('nobody.com');
    Dns::zones()->create('missing.com', owner: Owner::domain(9999));

    $one->down = true;
    automation()->sync();
    $one->down = false;
    check('server down: nothing happens', 13, count($one->data));
    check('reported once', 1, count(array_filter($GLOBALS['activity'], static fn ($m) => str_contains($m, 'could not be checked'))));

    automation()->sync(Owner::domain($ids['Expired']));
    check('only the changed one', [null, 12], [owner('expired.com'), count($one->data)]);
    automation()->run();
    check('the rest', ['active.com', 'client.com', 'grace.com', 'nobody.com', 'pending-transfer.com', 'redemption.com', 'suspended.com'], (static function () use ($one) {
        $names = array_keys($one->data);
        sort($names);

        return $names;
    })());
    check('copies', 6, Capsule::table(Schema::SNAPSHOTS)->count());

    automation()->sync(Owner::domain($ids['Active']), gone: true);
    check('domain about to be deleted', null, owner('active.com'));
    settings(['delete_expired' => '']);
    Dns::zones()->create('expired.com', owner: Owner::domain($ids['Expired']));
    Dns::zones()->create('fraud.com', owner: Owner::domain($ids['Fraud']));
    automation()->run();
    check('only one status switched off', ["domain #{$ids['Expired']}", null], [owner('expired.com'), owner('fraud.com')]);
    settings(['delete_missing' => '', 'delete_cancelled' => '']);
    Dns::zones()->create('missing.com', owner: Owner::domain(9999));
    Capsule::table('tbldomains')->update(['status' => 'Cancelled']);
    automation()->run();
    check('everything switched off', [true, true], [owner('missing.com') !== null, owner('grace.com') !== null]);
});

test('the statuses of version 1.0 become switches', function () {
    fresh();
    check('by default all', ['Cancelled', 'Expired', 'Transferred Away', 'Fraud', 'Terminated'], Dns::instance()->settings->deleteStatuses());
    settings(['delete_statuses' => ' expired,Cancelled, Redemption', 'delete_missing' => '']);
    check('before the upgrade', ['Cancelled', 'Expired'], Dns::instance()->settings->deleteStatuses());
    Settings::upgrade();
    Settings::upgrade();
    $saved = Capsule::table('tbladdonmodules')->orderBy('setting')->pluck('value', 'setting')->all();
    check('stored', ['delete_cancelled' => 'on', 'delete_expired' => 'on', 'delete_fraud' => '', 'delete_missing' => '', 'delete_terminated' => '', 'delete_transferred' => ''], $saved);
    settings([]);
    check('after it', ['Cancelled', 'Expired'], Dns::instance()->settings->deleteStatuses());
    fresh();
    settings(['delete_statuses' => '']);
    check('empty: never', [], Dns::instance()->settings->deleteStatuses());
});

test('a zone goes to whoever else has the name', function () {
    fresh();
    (new Templates())->save(20, '');
    $old = domain(1, 'example.com', 'Transferred Away');
    $new = domain(1, 'example.com', 'Active');
    Dns::zones()->create('example.com', [Record::a('example.com', '192.0.2.1')], Owner::domain($old));
    automation()->run();
    check('ordered again', "domain #$new", owner('example.com'));
    check('records kept', ['example.com A 192.0.2.1'], listing('example.com'));

    // someone orders a name without having it; later the real one arrives
    $squatter = domain(5, 'árvíz.com');
    automation()->order([], [$squatter]);
    domain(7, 'arviz.com', 'Active');
    automation()->run();
    check('a similar name is another name', "domain #$squatter", owner('árvíz.com'));
    Dns::records(Dns::zones()->find('árvíz.com'))->add([Record::mx('árvíz.com', 5, 'mx.evil.example')], 'x');
    $real = domain(6, 'árvíz.com', 'Active');
    automation()->run();
    check('Active wins over Pending', "domain #$real", owner('árvíz.com'));
    check('without the records of the other', [], listing(Name::zone('árvíz.com')));
    check('and may edit it', 1, (int) Capsule::table('tbldomains')->where('id', $real)->value('dnsmanagement'));

    $service = service(6, 'árvíz.com', 20, 'Active');
    $plain = service(6, 'árvíz.com', 21, 'Active');
    Capsule::table('tbldomains')->where('id', $real)->update(['status' => 'Expired']);
    Capsule::table('tbldomains')->where('id', $squatter)->update(['status' => 'Cancelled']);
    automation()->run();
    check('then a service with a template', "service #$service", owner('árvíz.com'));
    automation()->sync(Owner::service($service), gone: true);
    check('then one without', "service #$plain", owner('árvíz.com'));
    Capsule::table('tblhosting')->where('id', $service)->delete();
    automation()->sync(Owner::service($plain), gone: true);
    check('then nobody', null, owner('árvíz.com'));
});

test('nobody gets the name of another client', function () {
    [$one] = fresh();
    (new Templates())->save(20, '@ A 192.0.2.20');
    Capsule::table('tbldomainpricing')->insert(['extension' => '.co.uk']);
    $order = static function (string $name, int $client = 5): ?string {
        automation()->order([service($client, $name, 20)], []);

        return owner($name);
    };
    $victim = domain(6, 'victim.com', 'Active');
    check('Active domain without a zone', [null, null], [$order('victim.com'), $order('www.victim.com')]);
    Dns::zones()->create('victim.com', [Record::a('www.victim.com', '192.0.2.1')], Owner::domain($victim));
    check('below their zone', [null, null], [$order('www.victim.com'), $order('_acme-challenge.victim.com')]);
    check('the client can', true, $order('shop.victim.com', 6) !== null);
    Dns::zones()->create('provider.com');
    check('below a zone of nobody', null, $order('portal.provider.com'));
    check('domain extension', null, $order('co.uk'));
    check('below the domain of nobody', true, $order('sub.elsewhere.com') !== null);
    check('refusals are logged', 6, count(array_filter($GLOBALS['activity'], static fn ($m) => str_contains($m, 'was not created'))));

    // the order came before the real domain
    $early = $order('later.com');
    $below = $order('www.later.com');
    check('ordered', true, $early !== null && $below !== null);
    $later = domain(6, 'later.com', 'Active');
    automation()->run();
    check('goes to the Active domain', ["domain #$later", []], [owner('later.com'), listing('later.com')]);
    check('and below it', null, owner('www.later.com'));

    // not for the module to decide
    $agency = service(5, 'agency.com', 20, 'Active');
    Dns::zones()->create('agency.com', owner: Owner::service($agency));
    Dns::zones()->create('dns.direct.com', owner: Owner::client(5));
    domain(6, 'agency.com', 'Active');
    domain(6, 'direct.com', 'Active');
    automation()->run();
    check('zones in use stay', ["service #$agency", 'client #5'], [owner('agency.com'), owner('dns.direct.com')]);
    check('staff see them', ['agency.com' => ['client' => 6, 'domain' => 'agency.com'], 'dns.direct.com' => ['client' => 6, 'domain' => 'direct.com']], Dns::ownership()->disputed());
});

test('an ending zone and the orders of others', function () {
    fresh();
    (new Templates())->save(20, '');
    $zone = static function (string $name, Owner $owner): void {
        Dns::zones()->create($name, [Record::a($name, '192.0.2.1')], $owner);
    };
    $old = domain(6, 'victim.com', 'Expired');
    $zone('victim.com', Owner::domain($old));
    $service = service(6, 'victim.com', 20, 'Active');
    $squatter = domain(5, 'victim.com');
    service(5, 'victim.com', 20);
    automation()->run();
    check('own service first', ["service #$service", ['victim.com A 192.0.2.1']], [owner('victim.com'), listing('victim.com')]);
    Capsule::table('tblhosting')->where('id', $service)->update(['domainstatus' => 'Terminated']);
    automation()->run();
    check('then the order gets a new zone', ["domain #$squatter", []], [owner('victim.com'), listing('victim.com')]);

    $copy = (int) Capsule::table(Schema::SNAPSHOTS)->where('owner_type', 'service')->value('id');
    Dns::zones()->delete(Dns::zones()->find('victim.com'), 'x');
    automation()->restore($copy, 'x');
    check('a restored zone goes to its client', 'client #6', owner('victim.com'));

    // an order for a name whose zone the client has already
    $zone('direct.com', Owner::client(1));
    $id = domain(1, 'direct.com', 'Pending Transfer');
    automation()->order([], [$id]);
    Capsule::table('tbldomains')->where('id', $id)->update(['status' => 'Cancelled']);
    automation()->run();
    check('a cancelled order leaves it', 'client #1', owner('direct.com'));
});

test('zones change while the automation runs', function () {
    [$one] = fresh();
    $a = domain(1, 'a.com', 'Expired');
    $b = domain(1, 'b.com', 'Expired');
    $c = domain(1, 'c.com', 'Expired');
    foreach (['a.com' => $a, 'b.com' => $b, 'c.com' => $c] as $name => $id) {
        Dns::zones()->create($name, owner: Owner::domain($id));
    }
    $one->onDelete = static function () use ($b): void {
        Capsule::table('tbldomains')->where('id', $b)->update(['status' => 'Active']);
        Dns::ownership()->assign('c.com', 1, Owner::client(1));
    };
    automation()->run();
    check('only what is over now', [null, "domain #$b", 'client #1'], [owner('a.com'), owner('b.com'), owner('c.com')]);
    check('asked last under the lock', false, Dns::zones()->delete(Dns::zones()->find('b.com'), 'x', still: static fn (): bool => false));
});

test('the answer of the DNS server is lost', function () {
    [$one] = fresh();
    $one->loseAnswer = true;
    $id = domain(1, 'example.com');
    automation()->order([], [$id]);
    check('created all the same', ["domain #$id", 0], [owner('example.com'), Capsule::table(Schema::JOBS)->count()]);

    $one->loseAnswer = $one->downAfter = true;
    $id = domain(1, 'example.org');
    automation()->order([], [$id]);
    $one->down = $one->loseAnswer = $one->downAfter = false;
    // somebody else's order must not take the place of the waiting one
    $one->down = true;
    automation()->order([], [domain(2, 'example.org')]);
    $one->down = false;
    Capsule::table(Schema::JOBS)->update(['due_at' => time()]);
    automation()->run();
    $one->down = true;
    $one->asked = 0;
    automation()->order([], [domain(1, 'one.com'), domain(1, 'two.com'), domain(1, 'three.com')]);
    $one->down = false;
    check('a dead server is asked once', [1, 3], [$one->asked, Capsule::table(Schema::JOBS)->whereIn('zone', ['one.com', 'two.com', 'three.com'])->count()]);
    Capsule::table(Schema::JOBS)->whereIn('zone', ['one.com', 'two.com', 'three.com'])->delete();
    check('found later', ["domain #$id", 0], [owner('example.org'), Capsule::table(Schema::JOBS)->count()]);
});

test('a zone goes to another service of the client', function () {
    [$one] = fresh();
    $old = service(1, 'example.com', 7, 'Terminated');
    $new = service(1, 'example.com', 8, 'Active');
    service(2, 'other.com', 8, 'Active');
    Dns::zones()->create('example.com', [], Owner::service($old));
    Dns::zones()->create('other.com', [], Owner::service(service(1, 'other.com', 7, 'Terminated')));
    Dns::zones()->create('expired.com', [], Owner::domain(domain(1, 'expired.com', 'Expired')));
    service(1, 'expired.com', 8, 'Active');
    automation()->run();
    check('also if its product has no template', "service #$new", owner('example.com'));
    check('but not to that of another client, and not from an expired domain', [null, null], [owner('other.com'), owner('expired.com')]);
});

test('restored zones stay', function () {
    fresh();
    $id = domain(3, 'example.com', 'Cancelled');
    Dns::zones()->create('example.com', owner: Owner::domain($id));
    check('ending', ['Cancelled', null, 'deleted from WHMCS'], [(new Lifecycle(Dns::instance()))->ending(Owner::domain($id)), (new Lifecycle(Dns::instance()))->ending(Owner::client(3)), (new Lifecycle(Dns::instance()))->ending(Owner::service(99))]);
    automation()->run();
    automation()->restore((int) Capsule::table(Schema::SNAPSHOTS)->value('id'), 'x');
    check('the client has it', 'client #3', owner('example.com'));
    automation()->run();
    check('still', 'client #3', owner('example.com'));
    Dns::zones()->delete(Dns::zones()->find('example.com'), 'x');
    $new = domain(3, 'example.com', 'Active');
    check('owner of a new zone', "domain #$new", (string) automation()->ownerFor('example.com'));
});

test('SoluteDNS import', function () {
    [$one] = fresh();
    check('no tables', false, SoluteDnsImport::possible());
    Capsule::schema()->create('mod_solutedns_zones', static function ($t): void {
        $t->increments('id');
        $t->integer('client_id');
        $t->integer('local_id');
        $t->string('domain');
        $t->string('type');
    });
    Capsule::table('tblclients')->insert([['id' => 1], ['id' => 2]]);
    $solute = static fn (string $type, string $domain, int $client, int $local) => Capsule::table('mod_solutedns_zones')->insert(['type' => $type, 'domain' => $domain, 'client_id' => $client, 'local_id' => $local]);
    $solute('d', 'domain.com', 1, $domain = domain(1, 'domain.com', 'Active'));
    $solute('d', Name::zone('árvíz.com'), 1, domain(1, 'árvíz.com', 'Active'));
    $solute('d', 'over.com', 1, domain(1, 'over.com', 'Expired'));
    $solute('p', 'service.com', 2, $service = service(2, 'service.com', 1, 'Active'));
    $solute('s', 'client.com', 2, 0);
    $solute('s', 'lost.com', 77, 0);
    $solute('d', 'missing.com', 1, 999);
    $solute('d', 'moved.com', 1, domain(2, 'moved.com', 'Active'));
    $solute('d', 'renamed.com', 1, domain(1, 'other.com', 'Active'));
    $solute('d', 'no-zone.com', 1, domain(1, 'no-zone.com', 'Active'));
    $solute('d', 'ékezet.com', 1, domain(1, 'ékezet.com', 'Active', ['dnsmanagement' => 1]));
    foreach ([Name::zone('ékezet.com'), 'domain.com', Name::zone('árvíz.com'), 'over.com', 'service.com', 'client.com', 'lost.com', 'missing.com', 'moved.com', 'renamed.com', 'unknown.com'] as $name) {
        $one->data[$name] = [];
    }

    $import = new SoluteDnsImport(Dns::instance());
    $plan = $import->plan();
    check('ready', 6, count($plan['ready']));
    check('ending', ['over.com' => 'Expired'], $plan['ending']);
    $problems = array_keys($plan['problems']);
    sort($problems);
    check('problems', ['lost.com', 'missing.com', 'moved.com', 'no-zone.com', 'renamed.com'], $problems);
    check('unknown', ['unknown.com'], $plan['unknown']);
    check('hidden', ['domain.com', Name::zone('árvíz.com')], $plan['hidden']);
    check('nothing changed', 0, Capsule::table(Schema::ZONES)->count());

    check('no time: nothing imported', ['imported' => 0, 'left' => 6, 'errors' => []], $import->run(0));
    check('imported', ['imported' => 6, 'left' => 0, 'errors' => []], $import->run());
    check('owners', ["domain #$domain", "service #$service", 'client #2'], [owner('domain.com'), owner('service.com'), owner('client.com')]);
    check('repeated', [0, 6], [$import->run()['imported'], $import->plan()['done']]);

    // deleted from WHMCS and added again
    $solute('d', 'again.com', 1, 998);
    domain(1, 'again.com', 'Cancelled');
    $again = domain(1, 'again.com', 'Active');
    domain(1, 'again.com', 'Pending');
    domain(2, 'again.com', 'Active');
    $solute('p', 'service-again.com', 2, 997);
    $serviceAgain = service(2, 'service-again.com', 1, 'Active');
    $solute('d', 'other-client.com', 1, 996);
    $other = domain(2, 'other-client.com', 'Active');
    $solute('d', 'only-over.com', 1, 995);
    domain(1, 'only-over.com', 'Expired');
    $solute('d', 'ordered.com', 1, 994);
    domain(1, 'ordered.com', 'Pending');
    domain(2, 'ordered.com', 'Active');
    foreach (['again.com', 'service-again.com', 'other-client.com', 'only-over.com', 'ordered.com'] as $name) {
        $one->data[$name] = [];
    }
    $plan = $import->plan();
    check('found by name', ['again.com' => "domain #$again", 'service-again.com' => "service #$serviceAgain"], array_map(strval(...), $plan['ready']));
    check('not if it is over', 'the domain #995 does not exist in WHMCS', $plan['problems']['only-over.com']);
    check('not that of another client', "the domain #996 does not exist in WHMCS, but client #2 has other-client.com as domain #$other; SoluteDNS has the zone at client #1", $plan['problems']['other-client.com']);
    check('a mere order does not get it', true, str_contains($plan['problems']['ordered.com'], 'but client #2 has'));
    check('imported by name', 2, $import->run()['imported']);
});

<?php
/** What must stay impossible, and what runs only once in a while; part of run.php. */

use DnsManager\Backend\Cloudflare;
use DnsManager\Backends;
use DnsManager\Dns;
use DnsManager\Exception\BackendRejected;
use DnsManager\Exception\BackendUnavailable;
use DnsManager\Exception\DnsException;
use DnsManager\Exception\RecordNotFound;
use DnsManager\Name;
use DnsManager\Owner;
use DnsManager\Rdata;
use DnsManager\Record;
use DnsManager\RecordForm;
use DnsManager\RecordSet;
use DnsManager\Schema;
use DnsManager\Session;
use DnsManager\Settings;
use DnsManager\Templates;
use WHMCS\Database\Capsule;

test('no way to write what may not be in a zone', function () {
    fresh();
    $www = Record::a('www.example.com', '192.0.2.1');
    $zone = Dns::zones()->create('example.com', [$www]);
    $records = Dns::records($zone);
    $ways = [
        'add' => static fn (Record $r) => $records->add([$r], 'x'),
        'edit' => static fn (Record $r) => $records->edit($www->id(), $r, 'x'),
        'change: edited' => static fn (Record $r) => $records->change([$www->id() => $r], [], [], 'x'),
        'change: added' => static fn (Record $r) => $records->change([], [], [$r], 'x'),
        'ensure' => static fn (Record $r) => $records->ensure([$r], 'x'),
        'put' => static fn (Record $r) => $records->put($r, 'x'),
        'merge' => static fn (Record $r) => $records->merge([$r], 'x'),
        'replace' => static fn (Record $r) => $records->replace([$r], 'x'),
    ];
    foreach ($ways as $way => $write) {
        fails("$way: another zone", 'NAME_NOT_IN_ZONE', static fn () => $write(Record::a('www.example.org', '192.0.2.1')));
        fails("$way: SOA", 'INVALID_TYPE', static fn () => $write(Record::stored('example.com', 'SOA', 'a. b. 1 1 1 1 1', 60)));
        fails("$way: CNAME for the zone", 'CNAME_CONFLICT', static fn () => $write(Record::cname('example.com', 'a.example.net')));
    }
    $twice = [Record::a('a.example.com', '192.0.2.1'), Record::a('a.example.com', '192.0.2.1')];
    fails('merge: twice', 'DUPLICATE', static fn () => $records->merge($twice, 'x'));
    fails('replace: twice', 'DUPLICATE', static fn () => $records->replace($twice, 'x'));
    check('nothing was written', ['www.example.com A 192.0.2.1'], listing('example.com'));
});

test('many changes at once', function () {
    [$one] = fresh();
    [$a, $b, $c] = [Record::a('a.example.com', '192.0.2.1'), Record::a('b.example.com', '192.0.2.2'), Record::a('b.example.com', '192.0.2.3')];
    $zone = Dns::zones()->create('example.com', [$a, $b, $c]);
    $records = Dns::records($zone);
    $change = static fn (array $edited, array $removed = [], array $added = []) => $records->change($edited, $removed, $added, 'x');
    $before = listing('example.com');
    fails('like one that stays', 'DUPLICATE', static fn () => $change([$b->id() => $c]));
    fails('new one like one that stays', 'DUPLICATE', static fn () => $change([], [], [$c]));
    fails('CNAME next to one that stays', 'CNAME_CONFLICT', static fn () => $change([$b->id() => Record::cname('b.example.com', 'x.example.net')]));
    fails('CNAME next to a new one', 'CNAME_CONFLICT', static fn () => $change([], [], [Record::cname('n.example.com', 'x.example.net'), Record::a('n.example.com', '192.0.2.1')]));
    fails('changed and deleted', RecordNotFound::class, static fn () => $change([$a->id() => Record::a('a.example.com', '192.0.2.9')], [$a->id()]));
    $ns = array_values(array_filter($records->all(), static fn (Record $r): bool => $r->type === 'NS'));
    $moved = array_combine(array_map(static fn (Record $r): string => $r->id(), $ns), [Record::a('n1.example.com', '192.0.2.1'), Record::a('n2.example.com', '192.0.2.1')]);
    fails('the last NS becomes something else', 'NS_REQUIRED', static fn () => $change($moved));
    check('all or nothing', $before, listing('example.com'));

    $ttl = static fn (string $set): int => $one->data['example.com'][$set]->ttl;
    $change([$b->id() => Record::a('b.example.com', '192.0.2.4')], [], [Record::a('b.example.com', '192.0.2.5', 300)]);
    check('a new record sets the TTL', 300, $ttl('b.example.com A'));
    $change([$c->id() => Record::a('b.example.com', '192.0.2.3', 900)], [], [Record::a('b.example.com', '192.0.2.6', 60)]);
    check('but not over one that was changed', 900, $ttl('b.example.com A'));

    $one->data['example.com']['off.example.com A'] = new RecordSet('off.example.com', 'A', 60, [$off = Record::stored('off.example.com', 'A', '192.0.2.1', 60, true)]);
    $change([$off->id() => Record::a('off.example.com', '192.0.2.2', 60)]);
    check('disabled stays disabled', true, $one->data['example.com']['off.example.com A']->records[0]->disabled);
});

test('DNSSEC and its switch for clients', function () {
    fresh();
    Dns::use(new Dns(new FakeBackends([1 => new Cloudflare(FakeCloudflare::CONFIG, new FakeCloudflare())]), lock: Dns::instance()->lock));
    $zone = Dns::zones()->create('example.com', [Record::a('example.com', '192.0.2.1')], Owner::client(1));
    login(1);
    $signed = static fn (): bool => Dns::dnssec($zone)->enabled;
    $client = static fn (string $action): array => clientPage([], ['action' => $action, 'zone' => 'example.com']);

    check('refused', ['', false], [$client('dnssec_on')['done'], $signed()]);
    check('no button', false, clientPage(['zone' => 'example.com'])['dnssecSwitch']);
    settings(['client_dnssec' => 'on']);
    check('a button', true, clientPage(['zone' => 'example.com'])['dnssecSwitch']);
    check('signed', ['The zone is now signed. Have one of the DS records below registered to finish.', true], [$client('dnssec_on')['done'], $signed()]);
    settings(['client_dnssec' => '']);
    check('refused to stop it', ['', true], [$client('dnssec_off')['done'], $signed()]);
    settings(['client_dnssec' => 'on']);
    check('stopped', ['DNSSEC has been switched off.', false], [$client('dnssec_off')['done'], $signed()]);

    $staff = static fn (string $action): string => adminPage(['view' => 'zone', 'zone' => 'example.com', 'tab' => 'dnssec'], ['action' => $action]);
    check('staff: signed', [true, true], [str_contains($staff('dnssec_on'), 'is signed'), $signed()]);
    check('staff: stopped', [true, false], [str_contains($staff('dnssec_off'), 'not signed any more'), $signed()]);
    check('in the log', [2, 2], [Capsule::table(Schema::AUDIT)->where('action', 'DNSSEC enabled')->count(), Capsule::table(Schema::AUDIT)->where('action', 'DNSSEC disabled')->count()]);

    check('unknown action of a client', ['', true], [($page = $client('drop'))['done'], $page['error'] !== '']);
    check('unknown action of staff', true, str_contains($staff('drop'), 'Unknown action'));
});

test('the tokens of the forms', function () {
    $session = new Session('client');
    foreach ([[], ['dnsmanager_client_csrf' => ['x']], ['dnsmanager_client_csrf' => '']] as $_SESSION) {
        $_POST = ['dnsmanager_csrf' => $_SESSION['dnsmanager_client_csrf'] ?? ''];
        check('no token yet', false, $session->check());
        $token = $session->token();
        check('a new one that stays', [64, $token], [strlen($token), $session->token()]);
        $_POST = ['dnsmanager_csrf' => $token];
        check('accepted', true, $session->check());
        check('not in the other area', false, (new Session('admin'))->check());
    }
    $session->flash('done');
    check('a message is shown once', ['done', ''], [$session->takeFlash(), $session->takeFlash()]);
});

test('settings', function () {
    fresh();
    $switches = array_filter(Settings::fields(), static fn (array $field): bool => $field['Type'] === 'yesno');
    check('off unless switched on', ['client_edit_ns', 'client_dnssec'], array_keys(array_filter($switches, static fn (array $field): bool => $field['Default'] === '')));

    // the settings page of WHMCS asks for the fields first, then reads the values, and only then calls dnsmanager_upgrade()
    settings(['delete_statuses' => 'Cancelled', 'delete_fraud' => 'on']);
    dnsmanager_config();
    $shown = Capsule::table('tbladdonmodules')->pluck('value', 'setting')->all();
    ksort($shown);
    check('shown as they were in version 1.0', ['delete_cancelled' => 'on', 'delete_expired' => '', 'delete_fraud' => 'on', 'delete_terminated' => '', 'delete_transferred' => ''], $shown);

    Capsule::schema()->drop(Schema::JOBS);
    dnsmanager_upgrade(['version' => '1.0.0']);
    check('a table that is new', true, Capsule::schema()->hasTable(Schema::JOBS));
    foreach ([Schema::ZONES, Schema::JOBS, Schema::AUDIT, Schema::SNAPSHOTS, Schema::BACKENDS] as $table) {
        Capsule::schema()->dropIfExists($table);
    }
    check('activated', ['success', true], [dnsmanager_activate()['status'], Capsule::schema()->hasTable(Schema::ZONES)]);
});

test('hooks of services', function () {
    fresh();
    $run = static fn (string $name, int $id): mixed => $GLOBALS['hooks'][$name][0](['serviceid' => $id]);
    Dns::zones()->create('one.com', owner: Owner::service($one = service(1, 'one.com', 1, 'Active')));
    Dns::zones()->create('two.com', owner: Owner::service($two = service(1, 'two.com', 1, 'Active')));
    $run('AdminServiceEdit', $one);
    check('still active', "service #$one", owner('one.com'));
    Capsule::table('tblhosting')->where('id', $one)->update(['domainstatus' => 'Terminated']);
    $run('AdminServiceEdit', $one);
    check('terminated', [null, "service #$two"], [owner('one.com'), owner('two.com')]);
    $run('ServiceDelete', $two);
    check('deleted', null, owner('two.com'));
});

test('what an order gets', function () {
    [$one] = fresh();
    (new Templates())->save(0, '@ TXT x');
    // the client's own Active domain is no reason to take the zone of the order away
    $order = domain(1, 'own.com', 'Pending');
    domain(1, 'own.com', 'Active');
    Dns::zones()->create('own.com', owner: Owner::domain($order));
    automation()->run();
    check('its own name', "domain #$order", owner('own.com'));

    // "DNS Management" of the heir, if it may be switched on
    foreach (['on' => 1, '' => 0] as $setting => $expected) {
        settings(['enable_dnsmanagement' => $setting]);
        Dns::zones()->create("heir$expected.com", owner: Owner::domain(domain(1, "heir$expected.com", 'Cancelled')));
        $heir = domain(1, "heir$expected.com", 'Active');
        automation()->run();
        check("heir, setting \"$setting\"", ["domain #$heir", $expected], [owner("heir$expected.com"), (int) Capsule::table('tbldomains')->where('id', $heir)->value('dnsmanagement')]);
    }

    // orders that were cancelled while the server was away
    $one->down = true;
    $over = domain(1, 'over.com');
    automation()->order([], [$over]);
    Capsule::table('tbldomains')->where('id', $over)->update(['status' => 'Cancelled']);
    Capsule::table(Schema::JOBS)->update(['due_at' => time() - 1]);
    $one->down = false;
    automation()->run();
    check('no zone for a cancelled order', [null, 0], [owner('over.com'), Capsule::table(Schema::JOBS)->count()]);
});

test('numbers in forms', function () {
    $read = static fn (array $input): Record => RecordForm::read('example.com', $input + ['name' => '', 'type' => 'MX', 'priority' => '65535', 'content' => 'a.example.net', 'ttl' => '300']);
    check('highest priority', '65535 a.example.net', $read([])->content);
    fails('too high', 'INVALID_NUMBER', static fn () => $read(['priority' => '65536']));
    foreach (['', 'x', '-1', '1e3'] as $ttl) {
        fails("TTL \"$ttl\"", 'INVALID_TTL', static fn () => $read(['ttl' => $ttl]));
    }
    $texts = new DnsManager\Lang('english');
    check('TTLs up to what the server can', [60, 300, 600, 777, 900], array_keys(RecordForm::ttls([777, 0], 900, $texts)));
    check('their labels', '777 seconds', RecordForm::ttls([777], 900, $texts)[777]);
    check('types: those of the server, and the current one', ['A', 'TXT', 'LUA'], RecordForm::types(['TXT', 'A', 'X'], ['LUA', '', 'A']));
});

test('zone files in order', function () {
    fresh();
    $zone = Dns::zones()->create('example.com', [Record::a('b.example.com', '192.0.2.1'), Record::of('a.example.com', 'NS', 'ns.example.net'), Record::txt('example.com', 'x'), Record::a('example.com', '192.0.2.1')]);
    preg_match_all('/^(\S+)\. \d+ IN (\w+)/m', Dns::zones()->export($zone), $m, PREG_SET_ORDER);
    check('SOA, NS, the zone, the rest', ['example.com SOA', 'example.com NS', 'example.com NS', 'example.com A', 'example.com TXT', 'a.example.com NS', 'b.example.com A'], array_map(static fn (array $line): string => "$line[1] $line[2]", $m));
});

test('a zone that could not be created leaves nothing', function () {
    [$one] = fresh();
    // refuses, or does not answer and has no zone afterwards
    foreach ([BackendRejected::class, BackendUnavailable::class] as $error) {
        $one->onCreate = static fn () => throw new $error('no');
        fails("$error is passed on", $error, static fn () => Dns::zones()->create('example.com', owner: Owner::client(1)));
        check('and the name is free', null, Dns::ownership()->backendId('example.com'));
    }
});

test('a zone that its server does not have any more', function () {
    [$one] = fresh();
    Dns::zones()->create('example.com', owner: Owner::domain(domain(1, 'example.com', 'Cancelled')));
    unset($one->data['example.com']);
    automation()->run();
    check('forgotten', null, Dns::ownership()->backendId('example.com'));
});

test('what is done to a zone is in the log', function () {
    fresh();
    $zone = Dns::zones()->create('example.com');
    Dns::zones()->assign($zone, Owner::client(7), 'test');
    Dns::zones()->delete($zone, 'why', 'test');
    $log = Capsule::table(Schema::AUDIT)->where('source', 'test')->orderBy('id')->pluck('details', 'action')->all();
    check('assigned', ['from' => 'none', 'to' => 'client #7'], json_decode($log['zone assigned'] ?? '', true));
    check('deleted', 'why', json_decode($log['zone deleted'] ?? '', true)['reason'] ?? null);
});

test('changing a DNS server', function () {
    fresh();
    $backends = new Backends();
    $config = static fn (string $key): array => ['url' => 'http://127.0.0.1:1', 'api_key' => $key];
    $one = $backends->save('One', 'powerdns', $config('a'), ['ns1.example.net'], true);
    $two = $backends->save('Two', 'powerdns', $config('b'), ['ns2.example.net']);
    $open = $backends->get($two);
    $backends->save('New', 'powerdns', $config('c'), ['ns3.example.net'], id: $two);
    check('stored', ['New', $config('c'), ['ns3.example.net'], false], [$backends->settings($two)['name'], $backends->settings($two)['config'], $backends->nameservers($two), $backends->settings($two)['default']]);
    check('used at once', false, $backends->get($two) === $open);
    check('the other one is as it was', ['One', $config('a'), true], [$backends->settings($one)['name'], $backends->settings($one)['config'], $backends->settings($one)['default']]);
    fails('one that is not there', BackendUnavailable::class, static fn () => $backends->save('X', 'powerdns', $config('d'), [], id: 99));
    fails('an unknown type', DnsException::class, static fn () => $backends->save('X', 'bind', [], []));
});

test('staff import nameservers only when asked to', function () {
    fresh();
    $zone = Dns::zones()->create('example.com');
    $own = static fn (): array => array_values(array_map(static fn (Record $r): string => $r->content, array_filter(Dns::records($zone)->all(), static fn (Record $r): bool => $r->type === 'NS')));
    $import = static fn (array $more): string => adminPage(['view' => 'zone', 'zone' => 'example.com', 'tab' => 'file'], ['action' => 'import', 'mode' => 'merge', 'zonetext' => '@ NS ns.example.org.'] + $more);
    $import([]);
    check('not asked', ['ns1.example.net', 'ns2.example.net'], $own());
    $import(['ns' => '1']);
    check('asked', ['ns.example.org'], $own());
    check('the type and TTL of a record are selected', [1, 1], [
        preg_match('/<select[^>]*\[type\]" aria-label="Type" data-saved="NS">(?:<option value="\w+">\w+<\/option>)*<option value="NS" selected>/', $html = adminPage(['view' => 'zone', 'zone' => 'example.com'])),
        preg_match('/data-saved="3600">(?:<option value="\d+">[^<]+<\/option>)+<option value="3600" selected>1 hour</', $html),
    ]);
});

test('lengths', function () {
    $label = str_repeat('a', 63);
    check('a label of 63', "$label.com", Name::zone("$label.com"));
    fails('of 64', 'INVALID_NAME', static fn () => Name::zone("a$label.com"));
    $long = implode('.', [$label, $label, $label, str_repeat('a', 57), 'com']);
    check('a name of 253', 253, strlen(Name::zone($long)));
    fails('of 254', 'INVALID_NAME', static fn () => Name::zone(implode('.', [$label, $label, $label, str_repeat('a', 58), 'com'])));
    foreach (['', '.', '..'] as $name) {
        fails("\"$name\"", 'INVALID_NAME', static fn () => Name::zone($name));
    }
    check('a text of 4096', 4096, strlen(Rdata::validate('TXT', str_repeat('a', 4096))));
    fails('of 4097', 'CONTENT_TOO_LONG', static fn () => Rdata::validate('TXT', str_repeat('a', 4097)));
    check('a CAA value of 255', '0 issue "' . str_repeat('a', 255) . '"', Rdata::validate('CAA', '0 issue ' . str_repeat('a', 255)));
    foreach (['CAA' => '0 issue ' . str_repeat('a', 256), 'SSHFP' => '5 1 ' . str_repeat('a', 40), 'HTTPS' => '1', 'A' => 'é'] as $type => $content) {
        fails("$type", 'INVALID_CONTENT', static fn () => Rdata::validate($type, $content));
    }
});

<?php
/** Offline tests: composer install -d tests && php tests/run.php */

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/contract.php';

use DnsManager\Audit;
use DnsManager\Backend\Backend;
use DnsManager\Backend\PowerDns;
use DnsManager\Backend\RemoteZone;
use DnsManager\Backends;
use DnsManager\Dns;
use DnsManager\Exception\BackendRejected;
use DnsManager\Exception\BackendUnavailable;
use DnsManager\Exception\DnsException;
use DnsManager\Exception\RecordNotFound;
use DnsManager\Exception\ZoneExists;
use DnsManager\Http\Response;
use DnsManager\Http\Transport;
use DnsManager\Lock;
use DnsManager\Name;
use DnsManager\Owner;
use DnsManager\Rdata;
use DnsManager\Record;
use DnsManager\Schema;
use DnsManager\ZoneFile;
use WHMCS\Database\Capsule;

final class FakeBackends extends Backends
{
    /** @param array<int, Backend> $fakes */
    public function __construct(public array $fakes)
    {
    }

    public function ids(): array
    {
        return array_keys($this->fakes);
    }

    public function get(int $id): Backend
    {
        return $this->fakes[$id];
    }

    public function nameservers(int $id): array
    {
        return ['ns1.example.net', 'ns2.example.net'];
    }
}

/** SQLite has no GET_LOCK; the real one is tested in integration.php. */
final class CountingLock extends Lock
{
    public int $depth = 0;
    public int $count = 0;

    public function zone(string $zone, callable $work): mixed
    {
        if ($this->depth++ > 0) {
            throw new LogicException('nested lock');
        }
        $this->count++;
        try {
            return $work();
        } finally {
            $this->depth--;
        }
    }

    public function job(string $job, callable $work): void
    {
        $work();
    }
}

final class FakeTransport implements Transport
{
    public array $sent = [];

    public function __construct(private readonly Response|BackendUnavailable $answer)
    {
    }

    public function send(string $method, string $url, array $headers = [], ?string $body = null): Response
    {
        $this->sent[] = [$method, $url, $headers, $body];

        return $this->answer instanceof Response ? $this->answer : throw $this->answer;
    }
}

/** An empty WHMCS and two backends in memory. */
function fresh(): array
{
    $GLOBALS['activity'] = [];
    database(['driver' => 'sqlite', 'database' => ':memory:']);
    [$one, $two, $lock] = [new MemoryBackend(), new MemoryBackend(), new CountingLock()];
    Dns::use(new Dns(new FakeBackends([1 => $one, 2 => $two]), lock: $lock));

    return [$one, $two, $lock];
}

/** @return list<string> "name TYPE content", without SOA and the default NS */
function listing(string $zone): array
{
    $lines = [];
    foreach (Dns::records(Dns::zones()->find($zone))->all() as $record) {
        if ($record->type !== 'SOA' && !($record->type === 'NS' && $record->name === $zone)) {
            $lines[] = "{$record->name} {$record->type} {$record->content}";
        }
    }
    sort($lines);

    return $lines;
}

test('names', function () {
    check('IDN, case, trailing dot', Name::zone('árvíztűr.hu'), Name::zone('ÁrvízTűr.hu.'));
    check('punycode stays', 'xn--bcher-kva.example', Name::zone('XN--BCHER-KVA.example'));
    check('umlaut', 'xn--bcher-kva.example', Name::zone('bücher.example'));
    check('underscore and wildcard', '*._x.example.com', Name::record('*._x.Example.com'));
    foreach (['', '.', 'com', 'a..b', '-a.com', 'a b.com', str_repeat('a', 64) . '.com', '*.example.com'] as $bad) {
        fails("zone \"$bad\"", 'INVALID_NAME', static fn () => Name::zone($bad));
    }
    foreach (['a.*.example.com', '*', 'a/b.com'] as $bad) {
        fails("record \"$bad\"", 'INVALID_NAME', static fn () => Name::record($bad));
    }
    fails('an IP address is no host', 'INVALID_HOST', static fn () => Name::host('192.0.2.1'));
    fails('a bare name is no host', 'INVALID_HOST', static fn () => Name::host('mail'));
    check('candidates', ['a.b.example.com', 'b.example.com', 'example.com'], Name::zoneCandidates('a.b.example.com'));
    check('not within', false, Name::isWithin('notexample.com', 'example.com'));
});

test('record contents', function () {
    $good = [
        ['AAAA', '2001:DB8::0:1', '2001:db8::1'],
        ['MX', '010  Mail.Example.com.', '10 mail.example.com'],
        ['SRV', '0 0 0 .', '0 0 0 .'],
        ['CAA', '0 Issue letsencrypt.org', '0 issue "letsencrypt.org"'],
        ['TXT', '"v=spf1 " "-all"', 'v=spf1 -all'],
        ['TXT', 'v=spf1 -all', 'v=spf1 -all'],
        ['TXT', '"say \\"hi\\" \\195\\161"', 'say "hi" á'],
        ['TXT', 'a "b" c', 'a "b" c'],
        ['HTTPS', '1 . alpn="h2,h3"', '1 . alpn=h2,h3'],
        ['CNAME', 'bücher.example', 'xn--bcher-kva.example'],
    ];
    foreach ($good as [$type, $in, $out]) {
        check("$type $in", $out, Rdata::validate($type, $in));
        check("$type $in, read back", $out, Rdata::fromPresentation($type, Rdata::toPresentation($type, $out)));
    }
    $bad = [
        ['A', '999.1.1.1', 'INVALID_IPV4'], ['A', '::1', 'INVALID_IPV4'], ['AAAA', '192.0.2.1', 'INVALID_IPV6'],
        ['MX', 'mail.example.com', 'INVALID_CONTENT'], ['MX', '70000 mail.example.com', 'INVALID_NUMBER'], ['CNAME', '.', 'INVALID_NAME'],
        ['MX', '10 192.0.2.1', 'INVALID_HOST'], ['SSHFP', '4 2 abcd', 'INVALID_HASH'], ['TLSA', '3 1 1 zz', 'INVALID_CONTENT'],
        ['CAA', 'issue x', 'INVALID_CONTENT'], ['TXT', ' ', 'EMPTY_CONTENT'], ['TXT', str_repeat('x', 5000), 'CONTENT_TOO_LONG'],
        ['SOA', 'x', 'INVALID_TYPE'], ['LUA', 'A "x"', 'INVALID_TYPE'], ["A", "192.0.2.1\n", null],
    ];
    foreach ($bad as [$type, $in, $reason]) {
        $reason === null ? check('outer space is dropped', '192.0.2.1', Rdata::validate($type, $in)) : fails("$type $in", $reason, static fn () => Rdata::validate($type, $in));
    }
    $long = str_repeat('k', 600);
    check('a long text is split', [255, 255, 90], array_map(static fn ($s) => strlen(trim($s, '"')), explode(' ', Rdata::quote($long))));
    check('and joined', $long, Rdata::unquote(Rdata::quote($long)));
    foreach ([str_repeat('é', 2048), str_repeat('k', 60000), str_repeat('"', 60000)] as $long) {
        check('very long', true, Rdata::unquote(Rdata::quote($long)) === $long);
    }
    $bytes = implode('', array_map('chr', range(0, 255)));
    check('any byte survives', $bytes, Rdata::unquote(Rdata::quote($bytes)));
    fails('TTL', 'INVALID_TTL', static fn () => Record::a('a.example.com', '192.0.2.1', 5));
});

backendContract('memory', new MemoryBackend());

test('zone creation', function () {
    [$one, $two, $lock] = fresh();
    Capsule::table('tbladdonmodules')->insert(['module' => 'dnsmanager', 'setting' => 'hostmaster', 'value' => 'dns.admin@example.net']);
    $zone = Dns::zones()->create('Example.com', [Record::a('example.com', '192.0.2.1')], Owner::domain(7), 'test');
    check('name', 'example.com', $zone->name);
    check('NS', ['ns1.example.net', 'ns2.example.net'], Dns::zones()->nameservers($zone));
    $soa = $one->data['example.com']['example.com SOA']->records[0]->content;
    check('SOA', 'ns1.example.net. dns\.admin.example.net. ' . gmdate('Ymd') . '01 3600 900 604800 3600', $soa);
    check('record', ['example.com A 192.0.2.1'], listing('example.com'));
    check('owner', ['domain', 7], [Dns::ownership()->of('example.com')->type, Dns::ownership()->of('example.com')->id]);
    fails('again', ZoneExists::class, static fn () => Dns::zones()->create('example.com'));
    fails('on the other backend', ZoneExists::class, static fn () => Dns::zones()->create('example.com', backendId: 2));
    fails('a foreign record', 'NAME_NOT_IN_ZONE', static fn () => Dns::zones()->create('example.org', [Record::a('example.com', '192.0.2.1')]));
    check('nothing was made', null, Dns::zones()->find('example.org'));
    $own = Dns::zones()->create('example.org', [Record::of('example.org', 'NS', 'ns.other.net')]);
    check('own NS replace the default ones', ['ns.other.net'], Dns::zones()->nameservers($own));
    check('audit', ['zone created', 'test'], array_values((array) Capsule::table(Schema::AUDIT)->where('zone', 'example.com')->first(['action', 'source'])));
});

test('finding zones', function () {
    [$one, $two] = fresh();
    Dns::zones()->create('example.com');
    Dns::zones()->create('sub.example.com', backendId: 2);
    check('own zone', 'sub.example.com', Dns::zones()->findFor('sub.example.com')?->name);
    check('nearest parent', 'sub.example.com', Dns::zones()->findFor('_x.www.sub.example.com')?->name);
    check('backend', 2, Dns::zones()->findFor('a.sub.example.com')?->backendId);
    check('parent', 'example.com', Dns::zones()->findFor('*.example.com')?->name);
    check('none', null, Dns::zones()->findFor('www.example.org'));
    $one->down = true;
    fails('a backend that is down is not "no zone"', BackendUnavailable::class, static fn () => Dns::zones()->findFor('www.example.org'));
    fails('and no zone is created then', BackendUnavailable::class, static fn () => Dns::zones()->create('example.org', backendId: 2));
    check('nothing on the other one', ['sub.example.com'], array_keys($two->data));
});

test('ensure(): for other modules', function () {
    [$one] = fresh();
    $zone = Dns::zones()->create('example.com', [Record::txt('example.com', 'v=spf1 a -all', 300), Record::a('autoconfig.example.com', '192.0.2.1')]);
    $records = [
        Record::mx('example.com', 10, 'mail.example.net'),
        Record::txt('example.com', 'v=spf1 mx -all'),
        Record::txt('example.com', 'verification=1'),
        Record::cname('autoconfig.example.com', 'mail.example.net'),
        Record::cname('autodiscover.example.com', 'mail.example.net'),
    ];
    $result = Dns::records($zone)->ensure($records, 'mail');
    check('added', ['MX', 'TXT', 'CNAME'], array_map(static fn ($r) => $r->type, $result->added));
    check('conflicts', ['the name already has TXT v=spf1 a -all', 'the name already has A 192.0.2.1'], array_column($result->conflicts, 'reason'));
    check('the set keeps its TTL', 300, $one->data['example.com']['example.com TXT']->ttl);
    check('both TXT', 2, count($one->data['example.com']['example.com TXT']->records));
    $writes = $one->writes;
    $again = Dns::records($zone)->ensure($records, 'mail');
    check('again: nothing added', [0, 3, 2], [count($again->added), count($again->present), count($again->conflicts)]);
    check('again: nothing written', $writes, $one->writes);
    check('two MX in one call', 1, count(Dns::records($zone)->ensure([Record::mx('b.example.com', 1, 'x.example.net'), Record::mx('b.example.com', 2, 'y.example.net')], 'mail')->conflicts));
});

test('put(): one record of its name and type', function () {
    fresh();
    $zone = Dns::zones()->create('example.com', [Record::cname('_v.example.com', 'old.example.net'), Record::a('a.example.com', '192.0.2.1')]);
    check('changed', true, Dns::records($zone)->put(Record::cname('_v.example.com', 'new.example.net'), 'ssl'));
    check('same', false, Dns::records($zone)->put(Record::cname('_v.example.com', 'new.example.net'), 'ssl'));
    check('content', ['_v.example.com CNAME new.example.net', 'a.example.com A 192.0.2.1'], listing('example.com'));
    fails('not over another type', 'CNAME_CONFLICT', static fn () => Dns::records($zone)->put(Record::cname('a.example.com', 'x.example.net'), 'ssl'));
});

test('add, edit, remove', function () {
    [$one, , $lock] = fresh();
    $zone = Dns::zones()->create('example.com');
    $records = Dns::records($zone);
    $first = Record::a('www.example.com', '192.0.2.1');
    $records->add([$first, Record::a('www.example.com', '192.0.2.2')], 'client area');
    fails('twice', 'DUPLICATE', static fn () => $records->add([$first], 'x'));
    fails('all or nothing', 'CNAME_CONFLICT', static fn () => $records->add([Record::a('ok.example.com', '192.0.2.1'), Record::cname('www.example.com', 'a.example.net')], 'x'));
    check('nothing of it', ['www.example.com A 192.0.2.1', 'www.example.com A 192.0.2.2'], listing('example.com'));
    fails('CNAME at the zone', 'CNAME_CONFLICT', static fn () => $records->add([Record::cname('example.com', 'a.example.net')], 'x'));
    $records->edit($first->id(), Record::a('www2.example.com', '192.0.2.3', 600), 'x');
    check('moved', ['www.example.com A 192.0.2.2', 'www2.example.com A 192.0.2.3'], listing('example.com'));
    fails('the old one is gone', RecordNotFound::class, static fn () => $records->edit($first->id(), $first, 'x'));
    $www2 = Record::a('www2.example.com', '192.0.2.3');
    $records->edit($www2->id(), Record::a('www2.example.com', '192.0.2.3', 900), 'x');
    check('only the TTL', 900, $one->data['example.com']['www2.example.com A']->ttl);
    $records->edit($www2->id(), Record::cname('www2.example.com', 'www.example.com'), 'x');
    check('another type', true, isset($one->data['example.com']['www2.example.com CNAME']) && !isset($one->data['example.com']['www2.example.com A']));
    $ns = array_values(array_filter($records->all(), static fn ($r) => $r->type === 'NS'));
    $records->remove([$ns[0]->id()], 'x');
    fails('the last NS', 'NS_REQUIRED', static fn () => $records->remove([$ns[1]->id()], 'x'));
    $soa = array_values(array_filter($records->all(), static fn ($r) => $r->type === 'SOA'))[0];
    fails('the SOA', 'INVALID_TYPE', static fn () => $records->remove([$soa->id()], 'x'));
    $log = json_decode(Capsule::table(Schema::AUDIT)->where('action', 'record edited')->orderBy('id')->value('details'), true);
    check('audit', ['removed' => ['www.example.com. 3600 IN A 192.0.2.1'], 'added' => ['www2.example.com. 600 IN A 192.0.2.3']], $log);
    $writes = $lock->count;
    $records->all();
    check('reading takes no lock', $writes, $lock->count);
});

test('records of other software stay as they are', function () {
    [$one] = fresh();
    $zone = Dns::zones()->create('example.com');
    $one->data['example.com']['x.example.com A'] = new DnsManager\RecordSet('x.example.com', 'A', 60, [
        Record::stored('x.example.com', 'A', '192.0.2.1', 60, true), Record::stored('x.example.com', 'A', '192.0.2.2', 60),
    ]);
    $one->data['example.com']['l.example.com LUA'] = new DnsManager\RecordSet('l.example.com', 'LUA', 60, [Record::stored('l.example.com', 'LUA', 'A "x"', 60)]);
    Dns::records($zone)->add([Record::a('x.example.com', '192.0.2.3')], 'x');
    $set = $one->data['example.com']['x.example.com A']->records;
    check('disabled stays disabled', [true, false, false], array_map(static fn ($r) => $r->disabled, $set));
    fails('unknown types are not removed', 'INVALID_TYPE', static fn () => Dns::records($zone)->remove([Record::stored('l.example.com', 'LUA', 'A "x"', 60)->id()], 'x'));
});

test('deletion keeps a copy', function () {
    [$one] = fresh();
    $zone = Dns::zones()->create('example.com', [Record::txt('example.com', "é \"q\" \xff"), Record::mx('example.com', 10, 'mail.example.net')], Owner::service(5));
    $before = $one->data['example.com'];
    $export = Dns::zones()->export($zone);
    check('export', true, str_contains($export, "example.com. 3600 IN MX 10 mail.example.net.\n") && str_starts_with($export, "\$ORIGIN example.com.\nexample.com. 3600 IN SOA "));
    Dns::zones()->delete($zone, 'Transferred Away', 'cron');
    check('gone', null, Dns::zones()->find('example.com'));
    check('assignment gone', 'none', Dns::ownership()->of('example.com')->type);
    $row = Capsule::table(Schema::SNAPSHOTS)->first();
    $copy = Dns::snapshots()->get((int) $row->id);
    check('the copy as a zone file', $export, ZoneFile::write($copy->zone, $copy->sets));
    check('14 days', 14 * 86400, $row->expires_at - $row->created_at);
    check('not purged yet', 0, Dns::snapshots()->purge());
    Dns::zones()->restore((int) $row->id);
    check('restored', true, $before == $one->data['example.com']);
    check('owner restored', 5, Dns::ownership()->of('example.com')->id);
    fails('restored twice', ZoneExists::class, static fn () => Dns::zones()->restore((int) $row->id));
    Capsule::table(Schema::SNAPSHOTS)->update(['expires_at' => time() - 1]);
    fails('expired', DnsException::class, static fn () => Dns::snapshots()->get((int) $row->id));
    check('purged', 1, Dns::snapshots()->purge());

    Capsule::table('tbladdonmodules')->insert(['module' => 'dnsmanager', 'setting' => 'snapshot_days', 'value' => '0']);
    Dns::use(new Dns(new FakeBackends([1 => $one]), lock: new CountingLock()));
    Dns::zones()->delete(Dns::zones()->find('example.com'), 'x');
    check('0 days: no copy', 0, Capsule::table(Schema::SNAPSHOTS)->count());
});

test('a failed deletion keeps the assignment', function () {
    [$one] = fresh();
    $zone = Dns::zones()->create('example.com', owner: Owner::client(3));
    $one->down = true;
    fails('down', BackendUnavailable::class, static fn () => Dns::zones()->delete($zone, 'x'));
    check('assignment', 3, Dns::ownership()->clientOf('example.com'));
});

test('ownership follows WHMCS', function () {
    fresh();
    $id = Capsule::table('tbldomains')->insertGetId(['userid' => 1, 'domain' => 'árvíz.hu', 'status' => 'Active']);
    Capsule::table('tbldomains')->insert(['userid' => 1, 'domain' => 'expired.hu', 'status' => 'Expired']);
    $zone = Dns::zones()->create('árvíz.hu', owner: Owner::domain($id));
    check('client', 1, Dns::ownership()->clientOf($zone->name));
    Capsule::table('tbldomains')->where('id', $id)->update(['userid' => 2]);
    check('moved with the domain', 2, Dns::ownership()->clientOf($zone->name));
    check('active domain, IDN', true, Dns::ownership()->hasActiveDomain(2, $zone->name));
    check('without accents it is another name', false, Dns::ownership()->hasActiveDomain(2, 'arviz.hu'));
    check('expired', false, Dns::ownership()->hasActiveDomain(1, 'expired.hu'));
    check('nobody', null, Dns::ownership()->clientOf('example.com'));
});

test('backend settings', function () {
    fresh();
    Dns::use(null);
    check('not set up', false, Dns::available());
    $backends = Dns::instance()->backends;
    $id = $backends->save('Local', 'powerdns', ['url' => 'http://127.0.0.1:1', 'api_key' => 'secret'], ['NS1.example.net.', 'ns2.example.net'], true);
    check('set up', true, Dns::available());
    check('no plain key in the database', false, str_contains(json_encode(Capsule::table(Schema::BACKENDS)->first()), 'secret'));
    check('nameservers', ['ns1.example.net', 'ns2.example.net'], $backends->nameservers($id));
    check('opened', PowerDns::class, $backends->get($id)::class);
    $second = $backends->save('Second', 'powerdns', ['url' => 'http://127.0.0.1:2', 'api_key' => 'x'], ['ns.example.org'], true);
    check('new default first', [$second, $id], $backends->ids());
    fails('nothing listens there', BackendUnavailable::class, static fn () => $backends->get($id)->findZone('example.com'));
    Dns::use(null);
});

test('PowerDNS answers that are not what we asked for', function () {
    $zone = new RemoteZone('example.com', 'example.com.');
    $with = static fn (int $status, string $body): PowerDns => new PowerDns(['url' => 'http://x', 'api_key' => 'k'], new FakeTransport(new Response($status, $body)));
    foreach ([[401, 'Unauthorized'], [500, '{"error":"x"}'], [502, '<html>'], [200, '<html>'], [200, '{"a":1}'], [404, 'Not Found'], [302, '']] as [$status, $body]) {
        fails("$status $body is not \"no zone\"", BackendUnavailable::class, static fn () => $with($status, $body)->findZone('example.com'));
    }
    check('only an empty list is', null, $with(200, '[]')->findZone('example.com'));
    check('another zone is not ours', null, $with(200, '[{"name":"example.org.","id":"example.org."}]')->findZone('example.com'));
    fails('422', BackendRejected::class, static fn () => $with(422, '{"error":"bad"}')->apply($zone, []));
    fails('records missing', BackendUnavailable::class, static fn () => $with(200, '{}')->recordSets($zone));
    $http = new FakeTransport(new Response(200, '[]'));
    (new PowerDns(['url' => 'http://x/', 'api_key' => 'k'], $http))->findZone('example.com');
    check('request', ['GET', 'http://x/api/v1/servers/localhost/zones?zone=example.com.&dnssec=false', 'k'], [$http->sent[0][0], $http->sent[0][1], $http->sent[0][2]['X-API-Key']]);
});

test('a log that cannot be written does not undo the change', function () {
    fresh();
    Capsule::schema()->drop(Schema::AUDIT);
    Dns::zones()->create('example.com');
    check('zone', 'example.com', Dns::zones()->find('example.com')?->name);
    check('reported', 1, count($GLOBALS['activity']));
});

require __DIR__ . '/automation.php';
require __DIR__ . '/providers.php';
require __DIR__ . '/pages.php';
require __DIR__ . '/guards.php';

finish();

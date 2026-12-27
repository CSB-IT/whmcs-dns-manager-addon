<?php
/** Part of run.php: Route 53 and Cloudflare, and what the module does differently for them. */

use DnsManager\Automation;
use DnsManager\Backend\Capabilities;
use DnsManager\Backend\Cloudflare;
use DnsManager\Backend\RemoteZone;
use DnsManager\Backend\Route53;
use DnsManager\Dns;
use DnsManager\Exception\BackendRejected;
use DnsManager\Exception\BackendUnavailable;
use DnsManager\Exception\ZoneExists;
use DnsManager\Exception\ZoneIncomplete;
use DnsManager\Exception\ZoneNotFound;
use DnsManager\Http\AwsSignature;
use DnsManager\Http\Response;
use DnsManager\Http\Transport;
use DnsManager\Owner;
use DnsManager\Rdata;
use DnsManager\Record;
use DnsManager\RecordForm;
use DnsManager\RecordSet;
use DnsManager\Schema;
use DnsManager\ZoneFile;
use DnsManager\ZoneImport;
use WHMCS\Database\Capsule;

/** Gives the answers one after the other, and keeps the requests. */
final class ScriptedTransport implements Transport
{
    /** @var list<array{0: string, 1: string, 2: ?string}> */
    public array $requests = [];

    /** @param list<Response> $answers */
    public function __construct(private array $answers)
    {
    }

    public function send(string $method, string $url, array $headers = [], ?string $body = null): Response
    {
        $this->requests[] = [$method, substr($url, strlen('https://route53.amazonaws.com/2013-04-01/')), $body];

        return array_shift($this->answers) ?? throw new LogicException("No answer left for $method $url");
    }
}

backendContract('Cloudflare', new Cloudflare(FakeCloudflare::CONFIG, new FakeCloudflare()));

test('Cloudflare: what it knows of a record stays', function () {
    $api = new FakeCloudflare();
    $cloudflare = new Cloudflare(FakeCloudflare::CONFIG, $api);
    $zone = $cloudflare->createZone('example.com', RecordSet::group([Record::a('www.example.com', '192.0.2.1'), Record::a('www.example.com', '192.0.2.2')]));
    foreach ($api->records[$zone->id] as &$row) {
        $row = ['ttl' => 1, 'proxied' => true, 'comment' => 'kept'] + $row;
    }
    unset($row);
    check('TTL of a proxied record', 300, $cloudflare->recordSets($zone)[1]->ttl);
    $api->batches = [];
    $cloudflare->apply($zone, RecordSet::group([Record::a('www.example.com', '192.0.2.1'), Record::a('www.example.com', '192.0.2.3')]));
    check('one patch, without the TTL', [['patches']], array_map('array_keys', $api->batches));
    check('its fields', ['id', 'type', 'name', 'content'], array_keys($api->batches[0]['patches'][0]));
    check('still proxied', [[true, 'kept', '192.0.2.1'], [true, 'kept', '192.0.2.3']], array_map(static fn (array $r): array => [$r['proxied'], $r['comment'], $r['content']], array_values($api->records[$zone->id])));
    $api->batches = [];
    $cloudflare->apply($zone, RecordSet::group([Record::a('www.example.com', '192.0.2.3'), Record::a('www.example.com', '192.0.2.1')]));
    check('nothing to do, nothing sent', [], $api->batches);
});

test('Cloudflare: records', function () {
    $api = new FakeCloudflare();
    $cloudflare = new Cloudflare(FakeCloudflare::CONFIG, $api);
    $zone = $cloudflare->createZone('example.com', RecordSet::group([
        Record::of('example.com', 'ALIAS', 'target.example.net', 604800),
        Record::of('_sip._tcp.example.com', 'SRV', '1 2 5060 sip.example.net'),
        Record::of('example.com', 'CAA', '0 issue "letsencrypt.org; policy=ev"'),
        Record::of('example.com', 'HTTPS', '1 . alpn=h2,h3 port=8443'),
        Record::mx('example.com', 0, '.'),
        Record::of('_443._tcp.example.com', 'TLSA', '3 1 1 ' . str_repeat('12', 32)),
    ]));
    $rows = array_column(array_values($api->records[$zone->id]), null, 'type');
    check('ALIAS of the zone', ['CNAME', 'target.example.net', 86400], [$rows['CNAME']['type'], $rows['CNAME']['content'], $rows['CNAME']['ttl']]);
    check('SRV', ['priority' => 1, 'weight' => 2, 'port' => 5060, 'target' => 'sip.example.net'], $rows['SRV']['data']);
    check('CAA', ['flags' => 0, 'tag' => 'issue', 'value' => 'letsencrypt.org; policy=ev'], $rows['CAA']['data']);
    check('HTTPS', ['priority' => 1, 'target' => '.', 'value' => 'alpn="h2,h3" port=8443'], $rows['HTTPS']['data']);
    check('MX', [0, '.'], [$rows['MX']['priority'], $rows['MX']['content']]);
    check('a hash of digits is text', str_repeat('12', 32), $rows['TLSA']['data']['certificate']);
    fails('ALIAS elsewhere', BackendRejected::class, static fn () => $cloudflare->apply($zone, RecordSet::group([Record::of('www.example.com', 'ALIAS', 'x.example.net')])));
    $api->records[$zone->id]['loc'] = ['id' => 'loc', 'type' => 'LOC', 'name' => 'example.com', 'content' => '1 2 3 N', 'data' => ['x' => 1], 'ttl' => 1];
    $api->records[$zone->id]['old'] = ['id' => 'old', 'type' => 'TXT', 'name' => 'old.example.com', 'content' => 'no quotes', 'ttl' => 1];
    $sets = [];
    foreach ($cloudflare->recordSets($zone) as $set) {
        $sets["{$set->name} {$set->type}"] = [$set->records[0]->content, $set->ttl];
    }
    check('another type is listed', ['1 2 3 N', 300], $sets['example.com LOC']);
    check('text without quotes', ['no quotes', 300], $sets['old.example.com TXT']);
    $api->zones[$zone->id]['vanity_name_servers'] = ['ns1.example.com'];
    check('own nameservers', ['ns1.example.com'], $cloudflare->findZone('example.com')->nameservers);
    $api->zones[$zone->id]['type'] = 'partial';
    check('a zone with other DNS is not ours', [null, []], [$cloudflare->findZone('example.com'), $cloudflare->zones()]);
    fails('but its name is taken there', BackendRejected::class, static fn () => $cloudflare->createZone('example.com', []));
});

test('Cloudflare: deleting', function () {
    $api = new FakeCloudflare();
    $cloudflare = new Cloudflare(FakeCloudflare::CONFIG, $api);
    $zone = $cloudflare->createZone('example.com', RecordSet::group([Record::a('www.example.com', '192.0.2.1'), Record::of('example.com', 'CAA', '0 issue "ca.example"')]));
    $row = array_key_first($api->records[$zone->id]);
    $api->records[$zone->id][$row] = ['proxied' => true, 'comment' => 'kept', 'tags' => []] + $api->records[$zone->id][$row];
    $before = $cloudflare->recordSets($zone);
    $api->refuse = 'DELETE /zones/';
    $api->batches = [];
    fails('refused', BackendRejected::class, static fn () => $cloudflare->deleteZone($zone));
    check('emptied and written back', [['deletes'], ['posts']], array_map('array_keys', $api->batches));
    check('the same records', true, $before == $cloudflare->recordSets($zone));
    check('with what only Cloudflare knows', [true, 'kept'], [array_values($api->records[$zone->id])[0]['proxied'], array_values($api->records[$zone->id])[0]['comment']]);
    $api->refuse = "POST /zones/{$zone->id}/dns_records/batch";
    $cloudflare->deleteZone($zone);
    check('also with records that cannot be deleted', [], $api->zones);
});

test('Cloudflare: new zones', function () {
    $api = new FakeCloudflare();
    $cloudflare = new Cloudflare(FakeCloudflare::CONFIG, $api);
    $idn = $cloudflare->createZone('xn--rvz-9la1e.hu', RecordSet::group([Record::a('xn--rvz-9la1e.hu', '192.0.2.1')]));
    check('an IDN is found', [$idn->id, 'xn--rvz-9la1e.hu'], [$cloudflare->findZone('xn--rvz-9la1e.hu')?->id, $cloudflare->findZone('xn--rvz-9la1e.hu')?->name]);
    $api->blockAt = 2;
    fails('the records are not written', ZoneIncomplete::class, static fn () => $cloudflare->createZone('example.com', RecordSet::group([Record::a('example.com', '192.0.2.1')])));
    check('ALIAS', [true, false], [$cloudflare->capabilities()->accepts('example.com', 'ALIAS', 'example.com'), $cloudflare->capabilities()->accepts('www.example.com', 'ALIAS', 'example.com')]);
});

test('Cloudflare: errors and limits', function () {
    $api = new FakeCloudflare();
    $cloudflare = new Cloudflare(FakeCloudflare::CONFIG, $api);
    fails('a domain that is not registered', BackendRejected::class, static fn () => $cloudflare->createZone('new.unregistered', []));
    fails('a record it refuses', BackendRejected::class, static fn () => $cloudflare->createZone('example.com', RecordSet::group([Record::a('example.com', '192.0.2.66')])));
    check('leaves no zone', [], $api->zones);
    fails('a wrong token', BackendUnavailable::class, static fn () => (new Cloudflare(['api_token' => 'x'] + FakeCloudflare::CONFIG, $api))->findZone('example.com'));
    fails('a wrong account ID', BackendRejected::class, static fn () => (new Cloudflare(['account_id' => 'me@example.com'] + FakeCloudflare::CONFIG, $api))->check());
    for ($i = 0; $i < 120; $i++) {
        $api->create(['name' => "z$i.example", 'account' => ['id' => FakeCloudflare::CONFIG['account_id']], 'type' => 'full']);
    }
    check('pages of zones', 120, count($cloudflare->zones()));
    $many = array_map(static fn (int $i): Record => Record::a("h$i.z1.example", '192.0.2.1'), range(1, 450));
    $zone = $cloudflare->findZone('z1.example');
    $api->batches = [];
    $cloudflare->apply($zone, RecordSet::group($many));
    check('batches of 200', [200, 200, 50], array_map(static fn (array $b): int => count($b['posts']), $api->batches));
    $api->blockAt = 3;
    try {
        $cloudflare->apply($zone, array_map(static fn (Record $r): RecordSet => new RecordSet($r->name, 'A', 60, []), $many));
        check('blocked', true, false);
    } catch (BackendUnavailable $e) {
        check('says that a part is done', true, str_contains($e->getMessage(), 'a part of the change was made'));
    }
    $answer = new Response(200, '{"success":true,"result":null}');
    fails('no list is not "no zone"', BackendUnavailable::class, static fn () => (new Cloudflare(FakeCloudflare::CONFIG, new FakeTransport($answer)))->findZone('example.com'));
});

$zoneXml = static fn (string $id, string $name, bool $private = false): string => "<HostedZone><Id>/hostedzone/$id</Id><Name>$name.</Name><Config><PrivateZone>" . var_export($private, true) . '</PrivateZone></Config></HostedZone>';
$awsXml = static fn (string $root, string $body): Response => new Response(200, "<?xml version=\"1.0\"?>\n<$root xmlns=\"https://route53.amazonaws.com/doc/2013-04-01/\">$body</$root>");
$awsError = static fn (int $status, string $code): Response => new Response($status, "<?xml version=\"1.0\"?>\n<ErrorResponse xmlns=\"https://route53.amazonaws.com/doc/2013-04-01/\"><Error><Type>Sender</Type><Code>$code</Code><Message>Text of $code</Message></Error></ErrorResponse>");
$route53 = static function (Response ...$answers): array {
    $http = new ScriptedTransport($answers);

    return [new Route53(['access_key_id' => 'AKID', 'secret_access_key' => 'secret'], $http, retryDelay: 0), $http];
};

test('AWS signature', function () {
    // the example of the AWS documentation
    $headers = (new AwsSignature('AKIDEXAMPLE', 'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY', 'us-east-1', 'iam'))->sign(
        'GET',
        'https://iam.amazonaws.com/?' . AwsSignature::query(['Version' => '2010-05-08', 'Action' => 'ListUsers']),
        ['Content-Type' => 'application/x-www-form-urlencoded; charset=utf-8'],
        '',
        gmmktime(12, 36, 0, 8, 30, 2015)
    );
    check('Authorization', 'AWS4-HMAC-SHA256 Credential=AKIDEXAMPLE/20150830/us-east-1/iam/aws4_request, SignedHeaders=content-type;host;x-amz-date, '
        . 'Signature=5d672d79c15b13162d9279b0855cfba6789a8edb4c82c400e06b5924a6f2b5d7', $headers['Authorization']);
    check('query', 'a=%2A%20~&b=%5C052', AwsSignature::query(['b' => '\052', 'a' => '* ~']));
});

test('Route 53: zones', function () use ($route53, $awsXml, $zoneXml) {
    $list = static fn (string ...$zones): Response => $awsXml('ListHostedZonesByNameResponse', '<HostedZones>' . implode('', $zones) . '</HostedZones><IsTruncated>false</IsTruncated>');
    [$aws, $http] = $route53($list($zoneXml('ZPRIV', 'example.com', true), $zoneXml('ZPUB', 'example.com'), $zoneXml('ZNEXT', 'example.net')));
    check('the public one', 'ZPUB', $aws->findZone('example.com')?->id);
    check('asked for', 'hostedzonesbyname?dnsname=example.com.&maxitems=100', $http->requests[0][1]);
    check('the next one is not it', null, $route53($list($zoneXml('ZNEXT', 'example.net')))[0]->findZone('example.com'));
    fails('two of the same name', BackendRejected::class, static fn () => $route53($list($zoneXml('Z1', 'example.com'), $zoneXml('Z2', 'example.com')))[0]->findZone('example.com'));
    fails('exists', ZoneExists::class, static fn () => $route53($list($zoneXml('Z1', 'example.com')))[0]->createZone('example.com', []));
});

test('Route 53: special record sets', function () use ($route53, $awsXml, $awsError) {
    $alias = '<ResourceRecordSet><Name>example.com.</Name><Type>A</Type><AliasTarget><HostedZoneId>Z2FDTNDATAQYW2</HostedZoneId><DNSName>d123.cloudfront.net.</DNSName><EvaluateTargetHealth>false</EvaluateTargetHealth></AliasTarget></ResourceRecordSet>';
    $weighted = '<ResourceRecordSet><Name>w.example.com.</Name><Type>A</Type><SetIdentifier>blue</SetIdentifier><Weight>10</Weight><TTL>60</TTL><ResourceRecords><ResourceRecord><Value>192.0.2.1</Value></ResourceRecord></ResourceRecords></ResourceRecordSet>';
    $plain = '<ResourceRecordSet><Name>\052.example.com.</Name><Type>TXT</Type><TTL>300</TTL><ResourceRecords><ResourceRecord><Value>"\303\241 &lt;b&gt; \"q\""</Value></ResourceRecord></ResourceRecords></ResourceRecordSet>';
    $ns = '<ResourceRecordSet><Name>example.com.</Name><Type>NS</Type><TTL>172800</TTL><ResourceRecords><ResourceRecord><Value>ns-1.awsdns-01.org.</Value></ResourceRecord></ResourceRecords></ResourceRecordSet>';
    $first = $awsXml('ListResourceRecordSetsResponse', "<ResourceRecordSets>$alias$ns$plain</ResourceRecordSets><IsTruncated>true</IsTruncated><NextRecordName>w.example.com.</NextRecordName><NextRecordType>A</NextRecordType><NextRecordIdentifier>blue</NextRecordIdentifier>");
    $second = $awsXml('ListResourceRecordSetsResponse', "<ResourceRecordSets>$weighted</ResourceRecordSets><IsTruncated>false</IsTruncated>");
    $changed = $awsXml('ChangeResourceRecordSetsResponse', '<ChangeInfo/>');
    $zone = new RemoteZone('example.com', 'Z1');

    [$aws, $http] = $route53($first, $second);
    $sets = $aws->recordSets($zone);
    check('listed', [
        ['example.com', 'AWS', 'A alias of d123.cloudfront.net'], ['example.com', 'NS', 'ns-1.awsdns-01.org'],
        ['*.example.com', 'TXT', 'á <b> "q"'], ['w.example.com', 'AWS', 'A [blue] 192.0.2.1'],
    ], array_map(static fn (RecordSet $set): array => [$set->name, $set->type, $set->records[0]->content], $sets));
    check('second page', 'hostedzone/Z1/rrset?identifier=blue&name=w.example.com.&type=A', $http->requests[1][1]);
    $rows = RecordForm::rows(array_merge(...array_column($sets, 'records')), 'example.com', $aws->capabilities());
    check('editable', ['*'], array_column(array_filter($rows, static fn (array $row): bool => $row['editable']), 'name'));
    $file = ZoneFile::write('example.com', $sets);
    check('a comment in the zone file', true, str_contains($file, "\n; example.com. AWS A alias of d123.cloudfront.net\n"));
    check('which can be read', 2, count(ZoneFile::read('example.com', $file)));

    fails('an alias is not overwritten', BackendRejected::class, static fn () => $route53($first, $second)[0]->apply($zone, RecordSet::group([Record::a('example.com', '192.0.2.1')])));
    [$aws, $http] = $route53($first, $second, $changed);
    $aws->apply($zone, [new RecordSet('*.example.com', 'CNAME', 300, [Record::cname('*.example.com', 'x.example.net')]), new RecordSet('*.example.com', 'TXT', 300, []), new RecordSet('no.example.com', 'A', 300, [])]);
    $body = $http->requests[2][2];
    check('deleted as it was, before the CNAME', true, str_contains($body, "<Changes><Change><Action>DELETE</Action>$plain</Change><Change><Action>UPSERT</Action><ResourceRecordSet><Name>*.example.com.</Name><Type>CNAME</Type>"));
    check('what is not there is not deleted', false, str_contains($body, 'no.example.com'));
    [$aws, $http] = $route53($first, $second, $changed);
    $aws->apply($zone, RecordSet::group([Record::txt('t.example.com', 'á <b> "q"')]));
    check('escapes', true, str_contains($http->requests[2][2], '<Value>"\303\241 &lt;b&gt; \"q\""</Value>'));

    $dnssec = static fn (string $status): Response => $awsXml('GetDNSSECResponse', "<Status><ServeSignature>$status</ServeSignature></Status><KeySigningKeys/>");
    [$aws, $http] = $route53($dnssec('NOT_SIGNING'), $first, $second, $changed, $awsXml('DeleteHostedZoneResponse', '<ChangeInfo/>'));
    $aws->deleteZone($zone);
    check('emptied, then deleted', ['POST', 'DELETE'], array_column(array_slice($http->requests, 3), 0));
    check('with the special sets, but not its NS', [3, false], [substr_count($http->requests[3][2], 'DELETE'), str_contains($http->requests[3][2], 'awsdns')]);
    [$aws, $http] = $route53($dnssec('SIGNING'));
    fails('a signed zone', BackendRejected::class, static fn () => $aws->deleteZone($zone));
    check('was not touched', 1, count($http->requests));
    fails('a problem with the signing', BackendRejected::class, static fn () => $route53($dnssec('ACTION_NEEDED'))[0]->deleteZone($zone));
    $onlyNs = $awsXml('ListResourceRecordSetsResponse', "<ResourceRecordSets>$ns$weighted</ResourceRecordSets><IsTruncated>false</IsTruncated>");
    [$aws, $http] = $route53($dnssec('NOT_SIGNING'), $first, $second, $changed, $awsError(400, 'HostedZoneNotEmpty'), $onlyNs, $changed);
    fails('AWS refuses', BackendRejected::class, static fn () => $aws->deleteZone($zone));
    check('what is missing is written back', "<Changes><Change><Action>CREATE</Action>$alias</Change><Change><Action>CREATE</Action>$plain</Change></Changes>", preg_replace('~.*(<Changes>.*</Changes>).*~s', '$1', $http->requests[6][2]));
    [$aws] = $route53($dnssec('NOT_SIGNING'), $first, $second, $changed, new Response(500, ''), $awsError(404, 'NoSuchHostedZone'));
    $aws->deleteZone($zone);
});

test('Route 53: errors and limits', function () use ($route53, $awsXml, $awsError) {
    $zone = new RemoteZone('example.com', 'Z1');
    $empty = $awsXml('ListResourceRecordSetsResponse', '<ResourceRecordSets/><IsTruncated>false</IsTruncated>');
    $changed = $awsXml('ChangeResourceRecordSetsResponse', '<ChangeInfo/>');
    [$aws, $http] = $route53($awsError(400, 'Throttling'), $awsError(400, 'PriorRequestNotComplete'), $empty);
    check('busy: tried again', [[], 3], [$aws->recordSets($zone), count($http->requests)]);
    fails('busy for long', BackendUnavailable::class, static fn () => $route53(...array_fill(0, 3, $awsError(400, 'Throttling')))[0]->recordSets($zone));
    fails('a wrong key', BackendUnavailable::class, static fn () => $route53($awsError(403, 'InvalidClientTokenId'))[0]->check());
    fails('no XML', BackendUnavailable::class, static fn () => $route53(new Response(200, 'hello'))[0]->findZone('example.com'));
    fails('gone', ZoneNotFound::class, static fn () => $route53($awsError(404, 'NoSuchHostedZone'))[0]->recordSets($zone));
    $invalid = new Response(400, '<?xml version="1.0"?><InvalidChangeBatch xmlns="https://route53.amazonaws.com/doc/2013-04-01/"><Messages><Message>Bad one</Message></Messages></InvalidChangeBatch>');
    try {
        $route53($empty, $invalid)[0]->apply($zone, RecordSet::group([Record::a('example.com', '192.0.2.1')]));
        check('refused', true, false);
    } catch (BackendRejected $e) {
        check('says why', 'Route 53 answered 400: InvalidChangeBatch Bad one', $e->getMessage());
    }
    $many = array_map(static fn (int $i): Record => Record::a("h$i.example.com", '192.0.2.1'), range(1, 1100));
    [$aws, $http] = $route53($empty, $changed, $changed, $changed);
    $aws->apply($zone, RecordSet::group($many));
    check('500 writes in one request', [500, 500, 100], array_map(static fn (array $r): int => substr_count((string) $r[2], '<Change>'), array_slice($http->requests, 1)));
    [$aws, $http] = $route53($empty, $changed, $changed, $changed);
    $aws->apply($zone, RecordSet::group(array_map(static fn (int $i): Record => Record::txt("t$i.example.com", str_repeat('x', 3000)), range(1, 12))));
    check('32000 characters in one request', [5, 5, 2], array_map(static fn (array $r): int => substr_count((string) $r[2], '<Change>'), array_slice($http->requests, 1)));
});

test('A restore that was interrupted', function () {
    fresh();
    $api = new FakeCloudflare();
    Dns::use(new Dns(new FakeBackends([1 => new Cloudflare(FakeCloudflare::CONFIG, $api)]), lock: new CountingLock()));
    $zone = Dns::zones()->create('example.com', [Record::a('www.example.com', '192.0.2.1')], Owner::client(1));
    Dns::zones()->delete($zone, 'test');
    // the zone is asked for and created, then nothing more gets through
    $api->blockAt = 3;
    fails('interrupted', BackendUnavailable::class, static fn () => Dns::zones()->restore(1));
    $api->blockAt = null;
    check('an empty zone is left', [1, []], [count($api->zones), array_values(array_merge(...array_values($api->records)))]);
    fails('not for somebody else', ZoneExists::class, static fn () => Dns::zones()->restore(1, owner: Owner::client(2)));
    Dns::zones()->restore(1);
    check('the next try fills it', ['www.example.com A 192.0.2.1'], listing('example.com'));
    fails('but not one with records', ZoneExists::class, static fn () => Dns::zones()->restore(1));

    $api->blockAt = 5;
    $many = array_map(static fn (int $i): Record => Record::a("h$i.example.com", '192.0.2.1'), range(1, 450));
    $before = count($api->log);
    try {
        Dns::records(Dns::zones()->find('example.com'))->add($many, 'test');
        check('interrupted', true, false);
    } catch (BackendUnavailable $e) {
        check('says that a part was made', true, $e->partly);
    }
    check('and logs it', 1, Capsule::table(Schema::AUDIT)->where('action', 'records added, only a part')->count());
});

test('Several DNS servers', function () {
    [$one, $two] = fresh();
    $two->can = new Capabilities(['A', 'NS'], dnssec: false, assignsNameservers: true, immediate: false, maxTtl: 86400);
    foreach ([[1, 'one.com', 1], [2, 'two.com', 2], [3, 'three.com', 1]] as [$id, $name, $backend]) {
        Capsule::table('tbldomains')->insert(['id' => $id, 'userid' => 5, 'domain' => $name, 'status' => 'Cancelled']);
        Dns::zones()->create($name, [], Owner::domain($id), 'test', $backend);
    }
    $one->down = true;
    (new Automation(Dns::instance()))->run();
    check('one is down, the other goes on', [['one.com', 'three.com'], []], [array_keys($one->data), array_keys($two->data)]);
    check('said once', 1, count(array_filter($GLOBALS['activity'], static fn (string $line): bool => str_contains($line, 'could not be checked'))));
    $one->down = false;
    unset($one->data['three.com']);
    (new Automation(Dns::instance()))->run();
    check('a zone that is not there is reported', [[], 1], [array_keys($one->data), count(array_filter($GLOBALS['activity'], static fn (string $line): bool => str_contains($line, 'three.com was to be deleted')))]);

    $zone = Dns::zones()->create('ttl.com', [], null, 'test', 2);
    $put = static fn (): bool => Dns::records($zone)->put(Record::a('ttl.com', '192.0.2.1', 604800), 'test');
    check('a TTL that is too long is not written again and again', [true, false], [$put(), $put()]);
});

test('A new zone that is not listed yet', function () {
    [$one] = fresh();
    $one->can = new Capabilities(Rdata::TYPES, dnssec: false, assignsNameservers: true, immediate: false);
    $lagging = new class ($one) implements DnsManager\Backend\Backend {
        public bool $lags = true;
        public function __construct(private readonly MemoryBackend $real) {}
        public static function label(): string { return ''; }
        public static function fields(): array { return []; }
        public function capabilities(): Capabilities { return $this->real->capabilities(); }
        public function findZone(string $name): ?RemoteZone { return $this->lags ? null : $this->real->findZone($name); }
        public function zones(): array { return $this->real->zones(); }
        public function createZone(string $name, array $sets): RemoteZone { $this->real->createZone($name, []); throw new ZoneIncomplete('no such zone'); }
        public function deleteZone(RemoteZone $zone): void { $this->real->deleteZone($zone); }
        public function recordSets(RemoteZone $zone): array { return $this->real->recordSets($zone); }
        public function apply(RemoteZone $zone, array $sets): void { $this->real->apply($zone, $sets); }
        public function adoptZone(RemoteZone $zone): void {}
        public function check(): void {}
    };
    Dns::use(new Dns(new FakeBackends([1 => $lagging]), lock: new CountingLock()));
    Capsule::table(Schema::TEMPLATES)->insert(['product_id' => 0, 'records' => "@ 3600 IN A 192.0.2.1\n"]);
    Capsule::table('tbldomains')->insert(['id' => 1, 'userid' => 5, 'domain' => 'example.com', 'status' => 'Pending', 'dnsmanagement' => 0]);
    (new Automation(Dns::instance()))->order([], [1]);
    check('the owner is kept', 'domain #1', (string) Dns::ownership()->of('example.com'));
    $lagging->lags = false;
    Capsule::table('tbldomains')->update(['dnsmanagement' => 0]);
    Capsule::table(Schema::JOBS)->update(['due_at' => 1]);
    $one->down = true;
    $one->down = false;
    (new Automation(Dns::instance()))->run();
    check('the next try writes the records', ['example.com A'], array_keys($one->data['example.com']));
    check('DNS management that was switched off stays off', 0, (int) Capsule::table('tbldomains')->value('dnsmanagement'));
});

test('SVCB parameters', function () {
    check('entered with quotes', '1 . alpn=h2,h3 port=8443', Rdata::validate('HTTPS', '1 . alpn="h2,h3" port="8443"'));
    check('stored with quotes', '1 . alpn=h2 ipv4hint=192.0.2.1', Rdata::fromPresentation('HTTPS', '1 . alpn="h2" ipv4hint="192.0.2.1"'));
    check('quotes that are needed', '1 . x="a b"', Rdata::fromPresentation('HTTPS', '1 . x="a b"'));
    check('for a provider', '1 . alpn="h2,h3" port=8443 no-default-alpn ipv4hint="192.0.2.1"', Rdata::quoteParameters('1 . alpn=h2,h3 port=8443 no-default-alpn ipv4hint=192.0.2.1'));
});

test('A backend that makes the nameservers', function () {
    [$one] = fresh();
    $one->can = new Capabilities(['A', 'CNAME', 'NS', 'TXT'], dnssec: false, assignsNameservers: true, immediate: false, disabledRecords: false, otherTypes: []);
    $zone = Dns::zones()->create('example.com', [Record::a('example.com', '192.0.2.1'), Record::of('example.com', 'NS', 'ns9.example.net'), Record::of('sub.example.com', 'NS', 'ns9.example.net')]);
    check('neither SOA nor own NS records are sent', ['example.com A', 'sub.example.com NS'], array_keys($one->data['example.com']));
    fails('a type it does not have', 'INVALID_TYPE', static fn () => Dns::zones()->create('example.org', [Record::mx('example.org', 10, 'mail.example.net')]));
    check('no zone then', false, isset($one->data['example.org']));
    // as the provider lists them
    $one->data['example.com']['example.com NS'] = RecordSet::group([Record::of('example.com', 'NS', 'ns1.provider.example')])['example.com NS'];
    $records = Dns::records($zone);
    $ns = Record::of('example.com', 'NS', 'ns1.provider.example');
    fails('add', 'NS_FIXED', static fn () => $records->add([Record::of('example.com', 'NS', 'ns2.example.net')], 'test'));
    fails('edit', 'NS_FIXED', static fn () => $records->edit($ns->id(), Record::of('example.com', 'NS', 'ns2.example.net'), 'test'));
    fails('add a type it does not have', 'INVALID_TYPE', static fn () => $records->add([Record::mx('example.com', 10, 'mail.example.net')], 'test'));
    $result = ZoneImport::run($zone, "www 300 IN A 192.0.2.7\n; disabled: off 300 IN A 192.0.2.8\n@ 300 IN MX 10 mail\n@ 300 IN NS ns7.example.net.\n", ZoneImport::REPLACE, ZoneImport::NS_ALL, 3600, 'test');
    check('import', ['imported' => 1, 'skipped' => 3], $result);
    check('replaced', ['example.com NS ns1.provider.example', 'www.example.com A 192.0.2.7'], array_map(static fn (Record $r): string => "{$r->name} {$r->type} {$r->content}", $records->all()));
    Dns::zones()->delete($zone, 'test');
    Dns::zones()->restore(1);
    check('restored without the NS', ['www.example.com A'], array_keys($one->data['example.com']));
    check('which is in the log', true, str_contains((string) Capsule::table(Schema::AUDIT)->where('action', 'zone restored')->value('details'), 'ns1.provider.example'));
});

test('Copies of a deletion that fails', function () {
    [$one] = fresh();
    $zone = Dns::zones()->create('example.com', [Record::a('example.com', '192.0.2.1')]);
    $one->onDelete = static function () use ($one, $zone): void {
        $one->data['example.com'] = RecordSet::group([Record::a('example.com', '192.0.2.1')]);
        throw new BackendRejected('no');
    };
    $delete = static fn () => fails('refused', BackendRejected::class, static fn () => Dns::zones()->delete($zone, 'test'));
    $delete();
    $delete();
    $delete();
    check('one, also of what a failed deletion has left', 1, Capsule::table(Schema::SNAPSHOTS)->count());
    $one->data['example.com'] = [];
    $delete();
    check('with all the records', [1, 4], [Capsule::table(Schema::SNAPSHOTS)->count(), count(json_decode(Capsule::table(Schema::SNAPSHOTS)->value('records')))]);
    $one->data['example.com'] = RecordSet::group([Record::a('new.example.com', '192.0.2.1')]);
    $delete();
    check('another for something new', 2, Capsule::table(Schema::SNAPSHOTS)->count());
});

test('A zone whose records could not be written at first', function () {
    [$one] = fresh();
    $one->can = new Capabilities(Rdata::TYPES, dnssec: false, assignsNameservers: true, immediate: false);
    Capsule::table(Schema::TEMPLATES)->insert(['product_id' => 0, 'records' => "@ 3600 IN A 192.0.2.1\n"]);
    Capsule::table('tbldomains')->insert(['id' => 1, 'userid' => 5, 'domain' => 'example.com', 'status' => 'Pending']);
    $one->data['example.com'] = [];
    Dns::ownership()->assign('example.com', 1, Owner::domain(1));
    Capsule::table(Schema::JOBS)->insert(['zone' => 'example.com', 'owner_type' => 'domain', 'owner_id' => 1, 'product_id' => 0, 'tries' => 1, 'due_at' => 1, 'error' => '']);
    (new Automation(Dns::instance()))->run();
    check('the next try writes them', ['example.com A'], array_keys($one->data['example.com']));
});

<?php

use DnsManager\Backend\Backend;
use DnsManager\Backend\DnssecBackend;
use DnsManager\Exception\ZoneExists;
use DnsManager\Exception\ZoneNotFound;
use DnsManager\Record;
use DnsManager\RecordSet;

/**
 * What every backend has to do. Leaves nothing behind.
 *
 * @param string|null $name for a provider that only takes registered domains: one that it does not have yet
 */
function backendContract(string $label, Backend $backend, ?string $name = null): void
{
    $name ??= 'contract-' . bin2hex(random_bytes(4)) . '.test';
    $can = $backend->capabilities();
    $basic = static fn (): array => $can->assignsNameservers ? [] : RecordSet::group([
        Record::stored($name, 'SOA', "ns1.example.net. hostmaster.$name. 2020010101 3600 900 604800 3600", 3600),
        Record::of($name, 'NS', 'ns1.example.net'),
        Record::of($name, 'NS', 'ns2.example.net'),
    ]);
    $contents = static function (string $record, string $type) use ($backend, $name): array {
        foreach ($backend->recordSets($backend->findZone($name)) as $set) {
            if ($set->name === $record && $set->type === $type) {
                $found = array_map(static fn (Record $r): string => $r->content, $set->records);
                sort($found);
                return $found;
            }
        }
        return [];
    };

    test("$label: zones", function () use ($backend, $can, $name, $basic, $contents) {
        $backend->check();
        check('an unknown zone is null', null, $backend->findZone($name));
        $zone = $backend->createZone($name, $basic());
        check('name', $name, $zone->name);
        check('found', $zone->id, $backend->findZone($name)?->id);
        check('a name below it is not a zone', null, $backend->findZone("www.$name"));
        check('listed', true, in_array($name, array_map(static fn ($z) => $z->name, $backend->zones()), true));
        $nameservers = $contents($name, 'NS');
        if ($can->assignsNameservers) {
            check('NS of the provider', true, count($nameservers) >= 2);
        } else {
            check('NS', ['ns1.example.net', 'ns2.example.net'], $nameservers);
            check('SOA', 1, count($contents($name, 'SOA')));
        }
        fails('created twice', ZoneExists::class, static fn () => $backend->createZone($name, $basic()));
        $backend->adoptZone($zone);
        check('nothing lost by adopting', $nameservers, $contents($name, 'NS'));
    });

    test("$label: every record type survives a round trip", function () use ($backend, $can, $name, $contents) {
        $records = array_filter([
            Record::a("a.$name", '192.0.2.1'),
            Record::a("*.wild.$name", '192.0.2.2'),
            Record::of("a.$name", 'AAAA', '2001:DB8:0::1'),
            Record::of($name, 'ALIAS', 'target.example.net'),
            Record::of($name, 'CAA', '0 issue "letsencrypt.org"'),
            Record::cname("c.$name", 'Target.Example.net.'),
            Record::of("h.$name", 'HTTPS', '1 . alpn=h2,h3 port=8443'),
            Record::mx($name, 10, 'mail.example.net'),
            Record::mx("nomail.$name", 0, '.'),
            Record::of("sub.$name", 'NS', 'ns.example.net'),
            Record::of("p.$name", 'PTR', 'host.example.net'),
            Record::of("_sip._tcp.$name", 'SRV', '1 2 5060 sip.example.net'),
            Record::of("s.$name", 'SSHFP', '4 2 ' . str_repeat('AB', 32)),
            Record::of("_443._tcp.$name", 'TLSA', '3 1 1 ' . str_repeat('cd', 32)),
            Record::txt($name, 'v=spf1 -all'),
            Record::txt("odd.$name", 'a "quoted" \\ back; slash árvíz'),
            Record::txt("dkim._domainkey.$name", 'v=DKIM1; k=rsa; p=' . str_repeat('Ab1+/', 90)),
        ], static fn (Record $record): bool => $can->holds($record, $name));
        $zone = $backend->findZone($name);
        $backend->apply($zone, RecordSet::group($records));
        foreach ($records as $record) {
            check("{$record->type} {$record->name}", [$record->content], $contents($record->name, $record->type));
        }
    });

    test("$label: sets are replaced and deleted", function () use ($backend, $name, $contents) {
        $zone = $backend->findZone($name);
        $backend->apply($zone, RecordSet::group([Record::a("a.$name", '192.0.2.8', 300), Record::a("a.$name", '192.0.2.9', 300)]));
        check('replaced as a whole', ['192.0.2.8', '192.0.2.9'], $contents("a.$name", 'A'));
        check('the other type at the name stays', ['2001:db8::1'], $contents("a.$name", 'AAAA'));
        foreach ($backend->recordSets($zone) as $set) {
            if ($set->name === "a.$name" && $set->type === 'A') {
                check('TTL', 300, $set->ttl);
            }
        }
        $backend->apply($zone, [
            new RecordSet("a.$name", 'CNAME', 300, [Record::cname("a.$name", 'x.example.net')]),
            new RecordSet("a.$name", 'A', 300, []),
            new RecordSet("a.$name", 'AAAA', 300, []),
        ]);
        check('a CNAME in place of deleted records', ['x.example.net'], $contents("a.$name", 'CNAME'));
        check('deleted', [], $contents("a.$name", 'A'));
    });

    if ($backend instanceof DnssecBackend) {
        test("$label: DNSSEC", function () use ($backend, $name) {
            $zone = $backend->findZone($name);
            check('off', false, $backend->dnssec($zone)->enabled);
            $status = $backend->enableDnssec($zone);
            check('on', true, $status->enabled);
            check('a key', true, count($status->keys) > 0 && $status->keys[0]['dnskey'] !== '');
            check('DS records', true, count($status->ds) > 0);
            check('enabling again keeps the keys', $status->ds, $backend->enableDnssec($zone)->ds);
            $backend->apply($zone, RecordSet::group([Record::a("signed.$name", '192.0.2.1')]));
            $backend->disableDnssec($zone);
            check('off again', false, $backend->dnssec($zone)->enabled);
        });
    }

    test("$label: deletion", function () use ($backend, $name) {
        $zone = $backend->findZone($name);
        $backend->deleteZone($zone);
        check('gone', null, $backend->findZone($name));
        $backend->deleteZone($zone);
        fails('reading it', ZoneNotFound::class, static fn () => $backend->recordSets($zone));
        fails('writing it', ZoneNotFound::class, static fn () => $backend->apply($zone, RecordSet::group([Record::a($name, '192.0.2.1')])));
    });
}

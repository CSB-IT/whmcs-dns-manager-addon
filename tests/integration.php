<?php
/**
 * The same contract against a real PowerDNS, and the parts that need MySQL. Started by
 * tests/integration.sh, or by hand against a test server (it makes and deletes contract-*.test):
 *
 *     PDNS_URL=http://127.0.0.1:8081 PDNS_KEY=... php tests/integration.php
 *
 * MYSQL_PORT adds the MySQL tests; that database must be empty. AWS_EMULATOR is the address of a moto
 * server. The real providers are only asked when their variables are set; the test creates one zone in
 * that account, and deletes it again:
 *
 *     AWS_KEY_ID, AWS_SECRET         Route 53
 *     CF_TOKEN, CF_ACCOUNT, CF_ZONE  Cloudflare; CF_ZONE is a registered domain that has no zone there yet
 */

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/contract.php';

use DnsManager\Backend\Cloudflare;
use DnsManager\Backend\PowerDns;
use DnsManager\Backend\Route53;
use DnsManager\Dns;
use DnsManager\Exception\BackendUnavailable;
use DnsManager\Record;

$pdns = ['url' => getenv('PDNS_URL'), 'api_key' => getenv('PDNS_KEY')];
$mysql = ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => getenv('MYSQL_PORT'), 'database' => 'whmcs', 'username' => 'root', 'password' => 'test', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci'];

if (($argv[1] ?? '') === 'writer') {
    // one of the parallel writers: adds its own TXT records to the same name
    $capsule = new WHMCS\Database\Capsule();
    $capsule->addConnection($mysql);
    $capsule->setAsGlobal();
    $zone = Dns::zones()->find('parallel.test');
    for ($i = 0; $i < 10; $i++) {
        Dns::records($zone)->ensure([Record::txt('parallel.test', "writer {$argv[2]} record $i")], 'test');
    }
    exit(0);
}

if (getenv('PDNS_URL')) {
    backendContract('PowerDNS', new PowerDns($pdns));

    test('PowerDNS: a wrong key', function () use ($pdns) {
        fails('refused', BackendUnavailable::class, static fn () => (new PowerDns(['api_key' => 'wrong'] + $pdns))->check());
    });
}
if (getenv('AWS_EMULATOR')) {
    backendContract('Route 53 (emulator)', new Route53(['access_key_id' => 'test', 'secret_access_key' => 'test', 'endpoint' => getenv('AWS_EMULATOR')]));
}
if (getenv('AWS_KEY_ID')) {
    backendContract('Route 53', new Route53(['access_key_id' => getenv('AWS_KEY_ID'), 'secret_access_key' => getenv('AWS_SECRET')]));
}
if (getenv('CF_TOKEN')) {
    backendContract('Cloudflare', new Cloudflare(['api_token' => getenv('CF_TOKEN'), 'account_id' => getenv('CF_ACCOUNT')]), getenv('CF_ZONE') ?: exit("CF_ZONE is missing\n"));
}

if (getenv('MYSQL_PORT')) {
    test('MySQL: parallel writers lose nothing', function () use ($mysql, $pdns) {
        database($mysql);
        Dns::instance()->backends->save('Test', 'powerdns', $pdns, ['ns1.example.net', 'ns2.example.net'], true);
        $zone = Dns::zones()->create('parallel.test');
        $writers = [];
        for ($i = 0; $i < 5; $i++) {
            $writers[] = proc_open([PHP_BINARY, __FILE__, 'writer', (string) $i], [1 => STDOUT, 2 => STDERR], $pipes);
        }
        check('exit codes', [0, 0, 0, 0, 0], array_map('proc_close', $writers));
        check('all 50 records', 50, count(array_filter(Dns::records($zone)->all(), static fn ($r) => $r->type === 'TXT')));
        Dns::zones()->delete($zone, 'test');
        Dns::zones()->restore(1);
        check('restored', 53, count(Dns::records(Dns::zones()->find('parallel.test'))->all()));
        Dns::zones()->delete(Dns::zones()->find('parallel.test'), 'test');
    });
}

finish();

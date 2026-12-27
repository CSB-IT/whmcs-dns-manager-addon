<?php
/**
 * The same contract against a real PowerDNS, and the parts that need MySQL. Started by
 * tests/integration.sh, or by hand against a test server (it makes and deletes contract-*.test):
 *
 *     PDNS_URL=http://127.0.0.1:8081 PDNS_KEY=... php tests/integration.php
 *
 * MYSQL_PORT adds the MySQL tests; that database must be empty.
 */

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/contract.php';

use DnsManager\Backend\PowerDns;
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

backendContract('PowerDNS', new PowerDns($pdns));

test('PowerDNS: a wrong key', function () use ($pdns) {
    fails('refused', BackendUnavailable::class, static fn () => (new PowerDns(['api_key' => 'wrong'] + $pdns))->check());
});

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

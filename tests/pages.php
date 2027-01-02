<?php
/** The client area and admin pages, their texts, and the hooks; part of run.php. */

use DnsManager\Backend\Cloudflare;
use DnsManager\Backends;
use DnsManager\Dns;
use DnsManager\Lang as Texts;
use DnsManager\Name;
use DnsManager\Owner;
use DnsManager\Record;
use DnsManager\RecordForm;
use DnsManager\Schema;
use DnsManager\Templates;
use WHMCS\Authentication\CurrentUser;
use WHMCS\Database\Capsule;
use WHMCS\View\Menu\Item;

require __DIR__ . '/../dnsmanager.php';
require __DIR__ . '/../hooks.php';

/** A request the way WHMCS passes it on: with its input HTML-encoded. */
function request(array $get, ?array $post = null): void
{
    $encode = static fn (mixed $value): mixed => is_array($value) ? array_map($GLOBALS['encode'], $value) : htmlspecialchars((string) $value, ENT_QUOTES);
    $GLOBALS['encode'] = $encode;
    $_GET = $encode($get);
    $_POST = $post === null ? [] : $encode($post);
    $_SERVER['REQUEST_METHOD'] = $post === null ? 'GET' : 'POST';
}

function login(?int $client, bool $owner = true, string $permissions = ''): void
{
    CurrentUser::$client = $client;
    CurrentUser::$user = $client === null ? null : 100 + $client;
    Capsule::table('tblusers_clients')->delete();
    if ($client !== null) {
        Capsule::table('tblusers_clients')->insert(['auth_user_id' => 100 + $client, 'client_id' => $client, 'owner' => $owner, 'permissions' => $permissions]);
    }
}

/** @return array the "vars" of the client area page, with its rendered "html" */
function clientPage(array $get, ?array $post = null): array
{
    $_SESSION['dnsmanager_client_csrf'] = 'token';
    request(['m' => 'dnsmanager'] + $get, $post === null ? null : $post + ['dnsmanager_csrf' => 'token']);
    $page = dnsmanager_clientarea([]);
    static $smarty = null;
    if ($smarty === null) {
        $smarty = new Smarty();
        $smarty->setCompileDir(sys_get_temp_dir() . '/dnsmanager-test-' . getmypid());
        register_shutdown_function(static fn () => array_map('unlink', glob(sys_get_temp_dir() . '/dnsmanager-test-' . getmypid() . '/*')) && rmdir(sys_get_temp_dir() . '/dnsmanager-test-' . getmypid()));
    }
    $smarty->clearAllAssign();
    $smarty->assign($page['vars'] + ['token' => 'whmcs']);
    $page['vars']['html'] = $smarty->fetch(__DIR__ . '/../templates/' . $page['templatefile'] . '.tpl');

    return $page['vars'];
}

function adminPage(array $get, ?array $post = null): string
{
    $_SESSION['dnsmanager_admin_csrf'] = 'token';
    request(['module' => 'dnsmanager'] + $get, $post === null ? null : $post + ['dnsmanager_csrf' => 'token']);
    ob_start();
    dnsmanager_output(['modulelink' => 'addonmodules.php?module=dnsmanager']);

    return ob_get_clean();
}

test('the texts are complete in every language', function () {
    $load = static function (string $language): array {
        $_ADDONLANG = [];
        include __DIR__ . "/../lang/$language.php";

        return $_ADDONLANG;
    };
    $english = $load('english');
    foreach (['hungarian', 'german', 'slovenian', 'spanish', 'polish', 'czech', 'romanian', 'chinese', 'slovak', 'croatian', 'italian'] as $language) {
        $texts = $load($language);
        check("$language: same keys", array_keys($english), array_keys($texts));
        foreach ($english as $key => $text) {
            preg_match_all('/\{\w+\}/', $text, $a);
            preg_match_all('/\{\w+\}/', $texts[$key] ?? '', $b);
            check("$language: $key", [$a[0], true], [$b[0], trim($texts[$key] ?? '') !== '']);
        }
    }
    // every key the code can ask for
    $needed = array_map(static fn (string $type): string => 'help_' . strtolower($type), RecordForm::TYPES);
    array_push($needed, ...array_map(static fn (int $ttl): string => "ttl_$ttl", RecordForm::TTLS));
    $source = file_get_contents(__DIR__ . '/../lib/Client/Controller.php') . file_get_contents(__DIR__ . '/../lib/Lang.php');
    preg_match_all("/'((?:done|error|ttl)_[a-z_]+[a-z])'/", $source, $m);
    array_push($needed, ...$m[1]);
    preg_match_all('/\$L\.(\w+)/', file_get_contents(__DIR__ . '/../templates/clientarea.tpl'), $m);
    array_push($needed, ...$m[1]);
    foreach (['Name', 'Rdata', 'Record', 'RecordForm', 'RecordList', 'RecordRules', 'Records', 'ZoneFile', 'ZoneImport', 'Zones'] as $class) {
        preg_match_all("/ValidationException\(\s*'(\w+)'/", file_get_contents(__DIR__ . "/../lib/$class.php"), $m);
        array_push($needed, ...array_map(static fn (string $reason): string => 'error_' . strtolower($reason), $m[1]));
    }
    check('missing texts', [], array_values(array_diff(array_unique($needed), array_keys($english))));
    check('unused texts', [], array_values(array_diff(array_keys($english), $needed, ['nav_label', 'page_title'])));
    check('unknown language', 'DNS zones', (new Texts('klingon'))->get('zones_title'));
    check('no path tricks', 'DNS zones', (new Texts('../lang/german'))->get('zones_title'));
});

test('who may open the client page', function () {
    fresh();
    login(null);
    check('nobody', 'login', clientPage([])['mode']);
    login(1, false, 'products,domains,invoices');
    check('a user without the permission', 'denied', clientPage([])['mode']);
    login(1, false, 'domains,managedomains');
    check('a user with it', 'list', clientPage([])['mode']);
    login(1, false);
    CurrentUser::$masquerading = true;
    check('staff', 'list', clientPage([])['mode']);
    CurrentUser::$masquerading = false;
    login(1);
    check('the owner', 'list', clientPage([])['mode']);
});

test('clients see and change only their own zones', function () {
    fresh();
    $mine = domain(1, 'mine.com', 'Active', ['dnsmanagement' => 1]);
    $off = domain(1, 'off.com', 'Active');
    $theirs = domain(2, 'theirs.com', 'Active', ['dnsmanagement' => 1]);
    foreach (['mine.com' => Owner::domain($mine), 'off.com' => Owner::domain($off), 'theirs.com' => Owner::domain($theirs), 'service.com' => Owner::service(service(1, 'service.com', 1, 'Active')), 'direct.com' => Owner::client(1), 'nobody.com' => Owner::none()] as $name => $owner) {
        Dns::zones()->create($name, [Record::a("www.$name", '192.0.2.1')], $owner);
    }
    login(1);
    check('list', ['direct.com', 'mine.com', 'service.com'], array_column(clientPage([])['zones'], 'name'));
    foreach (['theirs.com', 'off.com', 'nobody.com', 'none.com', 'x', '../x'] as $name) {
        check("$name is not exported", 'list', clientPage(['zone' => $name, 'export' => '1'])['mode']);
        check("$name is not imported", '', clientPage([], ['action' => 'import', 'mode' => 'replace', 'zone' => $name, 'zonetext' => 'a A 192.0.2.1'])['done']);
        $page = clientPage(['zone' => $name]);
        check("$name is not shown", ['list', true], [$page['mode'], $page['error'] !== '']);
        $id = Name::tryZone($name) === null ? 'x' : Record::a("www.$name", '192.0.2.1')->id();
        foreach ([['action' => 'remove', 'ids' => [$id]], ['action' => 'edit', 'id' => $id, 'name' => 'x', 'type' => 'A', 'content' => '192.0.2.9', 'ttl' => '3600'], ['action' => 'add', 'name' => 'x', 'type' => 'A', 'content' => '192.0.2.9', 'ttl' => '3600'], ['action' => 'dnssec_on']] as $post) {
            check("$name {$post['action']}", ['list', ''], [($page = clientPage([], $post + ['zone' => $name]))['mode'], $page['done']]);
        }
    }
    check('theirs is as it was', ['www.theirs.com A 192.0.2.1'], listing('theirs.com'));
    foreach (['mine.com', 'service.com', 'direct.com'] as $name) {
        check("$name is shown", 'zone', clientPage(['zone' => $name])['mode']);
    }
    // the domain moves to another client: so does the zone
    Capsule::table('tbldomains')->where('id', $mine)->update(['userid' => 2]);
    check('moved away', 'list', clientPage(['zone' => 'mine.com'])['mode']);
});

test('the record editor of the client area', function () {
    [$one] = fresh();
    login(1);
    $zone = Dns::zones()->create('árvíz.com', [], Owner::client(1));
    $post = static fn (array $values): array => clientPage([], $values + ['zone' => $zone->name, 'name' => 'www', 'type' => 'A', 'priority' => '10', 'content' => '192.0.2.1', 'ttl' => '3600']);

    $page = $post(['action' => 'add']);
    check('added', ['The record has been added.', ['www.' . $zone->name . ' A 192.0.2.1']], [$page['done'], listing($zone->name)]);
    check('empty form again', '', $page['form']['content']);
    check('name in UTF-8', true, str_contains($page['html'], 'árvíz.com') && !str_contains($page['html'], 'hostmaster'));

    $page = $post(['action' => 'add', 'type' => 'TXT', 'name' => '@', 'content' => '<b>"R&amp;D"</b> \'x\'']);
    check('text as typed', true, in_array($zone->name . ' TXT <b>"R&amp;D"</b> \'x\'', listing($zone->name), true));
    check('escaped', [false, true], [str_contains($page['html'], '<b>"R'), str_contains($page['html'], '&lt;b&gt;&quot;R&amp;amp;D&quot;&lt;/b&gt;')]);
    $post(['action' => 'add', 'type' => 'MX', 'name' => '', 'content' => 'mail.example.net', 'priority' => '5']);
    check('MX', true, in_array($zone->name . ' MX 5 mail.example.net', listing($zone->name), true));

    $page = $post(['action' => 'add', 'content' => '192.0.2']);
    check('wrong', ['Enter a valid IPv4 address, e.g. 192.0.2.10', '192.0.2'], [$page['error'], $page['form']['content']]);
    check('the window is open again, with the error', [true, 1], [str_contains($page['html'], ' data-show>'), substr_count($page['html'], htmlspecialchars($page['error'], ENT_QUOTES))]);
    check('and closed otherwise', false, str_contains(clientPage(['zone' => $zone->name])['html'], ' data-show>'));
    Lang::$name = 'hungarian';
    check('in Hungarian', 'Adj meg egy érvényes IPv4-címet, például 192.0.2.10', $post(['action' => 'add', 'content' => '192.0.2'])['error']);
    Lang::$name = 'english';
    check('SOA', 'Records of this type cannot be edited here.', $post(['action' => 'add', 'type' => 'SOA', 'content' => 'a. b. 1 1 1 1 1'])['error']);

    $id = Record::a('www.' . $zone->name, '192.0.2.1')->id();
    $page = clientPage(['zone' => $zone->name, 'edit' => $id]);
    check('edited in the list', [$id, 'www', '192.0.2.1'], [$page['edit']['id'], $page['edit']['name'], $page['edit']['content']]);
    check('its row, and the one for the script', [2, 1], [substr_count($page['html'], '<tr class="dnsmanager-edit">'), substr_count($page['html'], 'name="id" form="dnsmanagerEdit" value="' . $id . '"')]);
    check('the form above stays empty', '', $page['form']['content']);
    $page = $post(['action' => 'edit', 'id' => $id, 'content' => 'x']);
    check('wrong edit stays an edit', [$id, 'x', '', 1], [$page['edit']['id'], $page['edit']['content'], $page['form']['content'], substr_count($page['html'], htmlspecialchars($page['error'], ENT_QUOTES))]);
    $page = $post(['action' => 'edit', 'id' => $id, 'content' => '192.0.2.2', 'ttl' => '5400']);
    check('edited', ['The record has been changed.', '', null], [$page['done'], $page['error'], $page['edit']]);
    check('odd TTL is offered', '5400 seconds', clientPage(['zone' => $zone->name, 'edit' => Record::a('www.' . $zone->name, '192.0.2.2')->id()])['editTtls'][5400] ?? null);
    $page = $post(['action' => 'edit', 'id' => $id, 'content' => '192.0.2.3']);
    check('somebody was faster: offered as a new one', [true, '192.0.2.3', true], [str_contains($page['error'], 'in the meantime'), $page['form']['content'], $page['adding']]);

    $_SESSION['dnsmanager_client_csrf'] = 'token';
    check('nothing selected', 'No record was selected.', $post(['action' => 'remove'])['done']);
    check('a pencil and a bin in each row that can be edited', [3, 3], [preg_match_all('/<a [^>]*data-dnsmanager-edit>/', $html = clientPage(['zone' => $zone->name])['html']), substr_count($html, 'form="dnsmanagerRemoveOne" name="ids[]"')]);
    check('one removed', 'The record has been deleted.', $post(['action' => 'remove', 'ids' => [Record::a('www.' . $zone->name, '192.0.2.2')->id()]])['done']);
    $two = [Record::a('x.' . $zone->name, '192.0.2.1'), Record::a('y.' . $zone->name, '192.0.2.1')];
    Dns::records($zone)->add($two, 'test');
    check('more removed', 'The selected records have been deleted.', $post(['action' => 'remove', 'ids' => array_map(static fn (Record $r): string => $r->id(), $two)])['done']);
    $ns = array_map(static fn (Record $r): string => $r->id(), array_filter(Dns::records($zone)->all(), static fn (Record $r): bool => $r->type === 'NS'));
    $locked = 'Records of this type cannot be edited here.';
    $page = clientPage(['zone' => $zone->name]);
    check('NS records are shown only', [false, false], [in_array('NS', $page['types'], true), $page['rows'][0]['type'] === 'NS' && $page['rows'][0]['editable']]);
    foreach (['remove' => ['ids' => array_values($ns)], 'edit' => ['id' => reset($ns)], 'add' => ['type' => 'NS', 'content' => 'ns.example.org']] as $action => $values) {
        check("NS $action", $locked, $post(['action' => $action] + $values)['error']);
    }
    check('NS into something else', $locked, $post(['action' => 'edit', 'id' => reset($ns), 'type' => 'A'])['error']);
    check('NS is not edited', null, clientPage(['zone' => $zone->name, 'edit' => reset($ns)])['edit']);
    settings(['client_edit_ns' => 'on']);
    check('switched on', true, in_array('NS', clientPage(['zone' => $zone->name])['types'], true));
    check('the last NS', 'The domain needs at least one NS record.', $post(['action' => 'remove', 'ids' => array_values($ns)])['error']);
    settings(['client_edit_ns' => '']);

    $page = clientPage([], ['action' => 'import', 'zone' => $zone->name, 'mode' => 'replace', 'zonetext' => "@ NS ns.evil.example\r\nsub NS ns.evil.example\r\n@ TXT \"a&amp;b <c>\"\r\n"]);
    check('import', ['1 record(s) imported. 2 record(s) were skipped, because they cannot be edited here.', [$zone->name . ' TXT a&amp;b <c>']], [$page['done'], listing($zone->name)]);
    $page = clientPage([], ['action' => 'import', 'zone' => $zone->name, 'mode' => 'replace', 'zonetext' => "ok A 192.0.2.1\nbad A x"]);
    check('wrong import', ['Line 2: Enter a valid IPv4 address, e.g. 192.0.2.10', true, "ok A 192.0.2.1\nbad A x"], [$page['error'], str_contains($page['html'], 'value="replace" id="dnsmanagerReplace" checked'), $page['import']['text']]);
    check('export link', true, str_contains($page['html'], 'export=1'));

    $page = $post(['action' => 'add', 'name' => 'csrf', 'dnsmanager_csrf' => 'wrong']);
    check('CSRF', ['The form has expired. Please try again.', 'csrf', false], [$page['error'], $page['form']['name'], in_array("csrf.{$zone->name} A 192.0.2.1", listing($zone->name), true)]);

    check('no DNSSEC here', null, $page['dnssec']);
    $one->down = true;
    $page = clientPage(['zone' => $zone->name]);
    check('server down', ['error', true], [$page['mode'], str_contains($page['html'], 'cannot be reached')]);
});

test('clients create the missing zone of a domain', function () {
    [$one] = fresh();
    (new Templates())->save(0, '{domain} TXT hello');
    login(1);
    $id = domain(1, 'árvíz.com', 'Active', ['dnsmanagement' => 1]);
    $off = domain(1, 'off.com', 'Active');
    $over = domain(1, 'over.com', 'Expired', ['dnsmanagement' => 1]);
    $theirs = domain(2, 'theirs.com', 'Active', ['dnsmanagement' => 1]);
    $taken = domain(1, 'taken.com', 'Pending Transfer', ['dnsmanagement' => 1]);
    Dns::zones()->create('taken.com', [], Owner::client(2));
    $page = clientPage(['domainid' => $id]);
    check('offered', [[$id, 'árvíz.com', true]], array_map(static fn ($row) => [$row['id'], $row['label'], $row['wanted']], $page['free']));
    check('nameservers', true, str_contains($page['html'], 'ns1.example.net, ns2.example.net'));
    foreach ([$off, $over, $theirs, 999] as $other) {
        check("domain $other", ['There is no DNS zone here that you can manage.', ''], [clientPage([], ['action' => 'create_zone', 'domainid' => $other])['error'], clientPage(['domainid' => $other])['done']]);
    }
    check('somebody else has it', true, str_contains(clientPage(['domainid' => $taken])['error'], 'not linked to your account'));
    check('still', true, str_contains(clientPage([], ['action' => 'create_zone', 'domainid' => $taken])['error'], 'not linked to your account'));
    $page = clientPage([], ['action' => 'create_zone', 'domainid' => $id]);
    check('created', ['zone', 'The DNS zone has been created.', "domain #$id"], [$page['mode'], $page['done'], owner('árvíz.com')]);
    check('from the template', [Name::zone('árvíz.com') . ' TXT hello'], listing(Name::zone('árvíz.com')));
    check('from the page of the domain', 'zone', clientPage(['domainid' => $id])['mode']);
    unset($one->data[Name::zone('árvíz.com')]);
    $page = clientPage(['zone' => Name::zone('árvíz.com')]);
    check('gone from its server: offered again', ['There is no DNS zone here that you can manage.', [[$id, true]]], [$page['error'], array_map(static fn ($row) => [$row['id'], $row['wanted']], $page['free'])]);
    check('created again', 'zone', clientPage([], ['action' => 'create_zone', 'domainid' => $id])['mode']);
});

test('admin pages', function () {
    [$one] = fresh();
    Capsule::table('tblclients')->insert([['id' => 1, 'companyname' => 'R&amp;D <x>', 'firstname' => 'A', 'lastname' => 'B'], ['id' => 2, 'companyname' => '', 'firstname' => 'C', 'lastname' => 'D']]);
    Capsule::table('tblproducts')->insert(['id' => 20, 'name' => 'Mail &amp; more']);
    $id = domain(1, 'example.com', 'Active');
    (new Templates())->save(0, '@ TXT x');

    check('create', true, str_contains(adminPage(['view' => 'zones'], ['action' => 'create', 'zone' => 'example.com', 'template' => '0']), "belongs to: domain #$id"));
    check('twice', true, str_contains(adminPage(['view' => 'zones'], ['action' => 'create', 'zone' => 'example.com', 'template' => '0']), 'exists already'));
    check('CSRF', true, str_contains(adminPage(['view' => 'zones'], ['action' => 'create', 'zone' => 'csrf.com', 'dnsmanager_csrf' => 'x']), 'expired'));
    Dns::zones()->create('árvíz.com');
    $html = adminPage([]);
    check('list', [true, true, true, false], [str_contains($html, 'árvíz.com'), str_contains($html, 'nobody'), str_contains($html, 'R&amp;D &lt;x&gt; (A B)'), str_contains($html, 'csrf.com')]);
    check('search', [true, false], [str_contains($html = adminPage(['q' => 'víz']), '>árvíz.com<'), str_contains($html, '>example.com<')]);
    check('without an owner', [true, false], [str_contains($html = adminPage(['unassigned' => '1']), '>árvíz.com<'), str_contains($html, '>example.com<')]);

    $post = static fn (array $values): string => adminPage(['view' => 'zone', 'zone' => 'example.com'], $values);
    $save = static fn (array $values): string => $post(['action' => 'save', 'complete' => '1'] + $values);
    $save(['new' => [['name' => 'www', 'type' => 'A', 'priority' => '10', 'content' => '192.0.2.2', 'ttl' => '3600']]]);
    check('import', true, str_contains($post(['action' => 'import', 'mode' => 'merge', 'zonetext' => "@ IN SOA a b 1 1 1 1 1\nnew A 192.0.2.3\n"]), '1 record(s) imported'));
    check('import error', true, str_contains($post(['action' => 'import', 'mode' => 'merge', 'zonetext' => "ok A 192.0.2.3\nnew A 192.0.2"]), 'Line 2'));
    check('records', ['example.com TXT x', 'new.example.com A 192.0.2.3', 'www.example.com A 192.0.2.2'], listing('example.com'));
    $post(['action' => 'import', 'mode' => 'replace', 'zonetext' => 'only A 192.0.2.4']);
    check('replaced', ['only.example.com A 192.0.2.4'], listing('example.com'));
    $save(['remove' => [Record::a('only.example.com', '192.0.2.4')->id()]]);
    check('removed', [], listing('example.com'));

    $tab = static fn (string $tab): string => adminPage(['view' => 'zone', 'zone' => 'example.com', 'tab' => $tab]);
    $parts = ['records' => 'name="new[NUMBER][name]"', 'file' => 'name="zonetext"', 'owner' => 'Delete zone</button>'];
    foreach (array_keys($parts) as $name) {
        check("only the tab $name", [$name], array_keys(array_filter($parts, static fn (string $part): bool => str_contains($tab($name), $part))));
    }
    check('no DNSSEC tab without DNSSEC', [false, true], [str_contains($tab('dnssec'), 'DNSSEC</a>'), str_contains($tab('dnssec'), $parts['records'])]);

    check('assign', 'client #2', (static function () use ($post) {
        $post(['action' => 'assign', 'owner' => 'client', 'client' => '2']);

        return owner('example.com');
    })());
    check('unknown client', true, str_contains($post(['action' => 'assign', 'owner' => 'client', 'client' => '99']), 'no such client'));
    $post(['action' => 'assign', 'owner' => "domain:$id"]);
    check('back', "domain #$id", owner('example.com'));
    Capsule::table('tbldomains')->where('id', $id)->update(['status' => 'Cancelled']);
    check('warning', true, str_contains(adminPage(['view' => 'zone', 'zone' => 'example.com']), 'will delete this zone'));

    check('delete', true, str_contains($post(['action' => 'delete']), 'was deleted'));
    check('gone', true, str_contains(adminPage(['view' => 'zone', 'zone' => 'example.com']), 'is not on the DNS server'));
    check('kept', true, str_contains($html = adminPage(['view' => 'deleted']), 'deleted by staff'));
    check('can be downloaded', true, str_contains($html, 'view=deleted&amp;export=' . Capsule::table(Schema::SNAPSHOTS)->value('id') . '"'));
    check('no such copy', true, str_contains(adminPage(['view' => 'deleted', 'export' => '999']), 'no copy #999'));
    check('restore', true, str_contains(adminPage(['view' => 'deleted'], ['action' => 'restore', 'id' => Capsule::table(Schema::SNAPSHOTS)->value('id')]), 'belongs to: client #1'));

    check('template', true, str_contains(adminPage(['view' => 'templates'], ['action' => 'save', 'product' => '20', 'records' => '@ MX 10 mail.example.net']), 'was saved'));
    check('shown', true, str_contains($html = adminPage(['view' => 'templates']), 'Mail &amp; more') && str_contains($html, 'mail.example.net'));
    check('wrong template keeps the text', true, str_contains(adminPage(['view' => 'templates'], ['action' => 'save', 'product' => '20', 'records' => '@ MX 10 oops']), '@ MX 10 oops'));
    foreach (['7', ''] as $product) {
        check('no product', true, str_contains(adminPage(['view' => 'templates'], ['action' => 'save', 'product' => $product, 'records' => 'a A 192.0.2.1']), 'Choose a product'));
    }
    check('default template untouched', false, str_contains((new Templates())->all()[Templates::DEFAULT] ?? '', '192.0.2.1'));
    check('nothing disputed', false, str_contains(adminPage(['view' => 'zones']), 'Name belongs to another client'));
    Dns::zones()->create('agency.com', owner: Owner::client(1));
    domain(2, 'agency.com', 'Active');
    check('disputed', true, str_contains(adminPage(['view' => 'zones']), 'Name belongs to another client'));
    check('nor for the client to take', 'The DNS zone of this domain cannot be created automatically. Please contact our support.', (static function (): string {
        login(1);
        domain(2, 'theirs.net', 'Active');

        return clientPage([], ['action' => 'create_zone', 'domainid' => (string) domain(1, 'theirs.net', 'Pending', ['dnsmanagement' => 1])])['error'];
    })());
    adminPage(['view' => 'templates'], ['action' => 'delete', 'product' => '20']);
    check('template deleted', false, (new Templates())->has(20));

    check('log', true, str_contains(adminPage(['view' => 'log', 'q' => 'example.com']), 'zone restored'));
    check('no SoluteDNS', true, str_contains(adminPage(['view' => 'import']), 'no SoluteDNS tables'));
    check('unknown view', true, str_contains(adminPage(['view' => 'x']), 'New zone'));
    $one->down = true;
    check('server down', true, str_contains(adminPage([]), 'errorbox'));

    // the settings of the server: a real repository, and nothing that listens
    Dns::use(new Dns(new Backends(), lock: Dns::instance()->lock));
    check('set up first', true, str_contains(adminPage([]), 'Set up the DNS server first'));
    $server = ['action' => 'save', 'id' => '', 'type' => 'powerdns', 'name' => 'Local', 'config_url' => 'http://127.0.0.1:1', 'config_api_key' => 'topsecret', 'config_kind' => 'Native', 'nameservers' => "ns1.example.net\nns2.example.net"];
    $html = adminPage(['view' => 'backends'], $server);
    check('tested before it is saved', [true, 0], [str_contains($html, 'errorbox'), Capsule::table(Schema::BACKENDS)->count()]);
    check('the key is not sent back', false, str_contains($html, 'topsecret'));
    check('kind: one of two', 1, preg_match('~<select name="config_kind"[^>]*><option value="Native" selected>Native</option><option value="Master">Master</option></select>~', $html));
    check('no other kind', true, str_contains(adminPage(['view' => 'backends'], ['config_kind' => 'Slave'] + $server), 'not one of the choices'));
    check('no nameservers', true, str_contains(adminPage(['view' => 'backends'], ['nameservers' => ' '] + $server), 'at least one nameserver'));
    Dns::instance()->backends->save('Local', 'powerdns', ['url' => 'http://127.0.0.1:1', 'api_key' => 'topsecret'], ['ns1.example.net'], true);
    check('shown without the key', [true, false], [str_contains($html = adminPage(['view' => 'backends']), 'http://127.0.0.1:1'), str_contains($html, 'topsecret')]);

    $old = Dns::instance()->backends->save('Old', 'powerdns', ['url' => 'http://127.0.0.1:1', 'api_key' => 'x', 'kind' => 'Primary'], ['ns1.example.net']);
    check('a kind saved by version 1.0 is not lost', true, str_contains(adminPage(['view' => 'backends']), '<option value="Primary" selected>'));
    check('and can be saved again', false, str_contains(adminPage(['view' => 'backends'], ['id' => (string) $old, 'config_kind' => 'Primary'] + $server), 'not one of the choices'));
    Capsule::table(Schema::BACKENDS)->where('id', $old)->delete();

    // the other types
    $html = adminPage(['view' => 'backends', 'type' => 'cloudflare']);
    check('form of the type', [true, true, false], [str_contains($html, 'config_account_id'), str_contains($html, 'name="type" value="cloudflare"'), str_contains($html, 'config_access_key_id')]);
    check('one field for nameservers, of PowerDNS', 1, substr_count($html, 'name="nameservers"'));
    $new = ['action' => 'save', 'id' => '', 'type' => 'cloudflare', 'name' => '', 'config_api_token' => 'topsecret', 'config_account_id' => 'wrong'];
    $html = adminPage(['view' => 'backends'], $new);
    check('refused: shown again with its type', [true, true, false], [str_contains($html, 'has 32 characters'), str_contains($html, 'value="wrong"'), str_contains($html, 'topsecret')]);
    check('a setting is missing', true, str_contains(adminPage(['view' => 'backends'], ['type' => 'route53', 'config_access_key_id' => 'x'] + $new), 'Secret access key is missing'));
    $id = Dns::instance()->backends->save('AWS', 'route53', ['access_key_id' => 'AKID', 'secret_access_key' => 'topsecret', 'delegation_set_id' => ''], []);
    check('its type cannot be changed', true, str_contains(adminPage(['view' => 'backends'], ['id' => (string) $id, 'config_access_key_id' => ''] + $new), 'Access key ID is missing'));
});

test('the record editor of the admin area', function () {
    [$one] = fresh();
    $www = Record::a('www.example.com', '192.0.2.1');
    $mail = Record::a('mail.example.com', '192.0.2.2');
    $text = Record::txt('example.com', '1e3 <b>"R&amp;D"</b>');
    $mx = [Record::mx('example.com', 10, 'a.example.net', 300), Record::mx('example.com', 20, 'b.example.net', 300)];
    Dns::zones()->create('example.com', [$www, $mail, $text, ...$mx]);
    $row = static fn (Record $record, array $changes = []): array => $changes + array_intersect_key(RecordForm::fields($record, 'example.com'), array_flip(['name', 'type', 'priority', 'content', 'ttl']));
    $save = static fn (array $values): string => adminPage(['view' => 'zone', 'zone' => 'example.com', 'tab' => 'records'], $values + ['action' => 'save', 'complete' => '1']);
    $blank = ['name' => '', 'type' => 'A', 'priority' => '10', 'content' => '', 'ttl' => '3600'];
    $before = listing('example.com');

    $html = adminPage(['view' => 'zone', 'zone' => 'example.com']);
    check('every record is a row of fields', 5 + 2, substr_count($html, 'name="remove[]"'));
    check('escaped', [false, true], [str_contains($html, '<b>"R'), str_contains($html, 'value="1e3 &lt;b&gt;&quot;R&amp;amp;D&quot;&lt;/b&gt;"')]);
    check('no SOA', false, str_contains($html, 'hostmaster'));

    check('untouched rows', [true, $before], [str_contains($save(['records' => [$www->id() => $row($www), $text->id() => $row($text)], 'new' => [$blank]]), 'nothing to save'), listing('example.com')]);
    check('PHP dropped fields', [true, $before], [str_contains($save(['remove' => [$www->id()], 'complete' => '']), 'too many changes'), listing('example.com')]);

    $html = $save([
        'records' => [$www->id() => $row($www, ['content' => '192.0.2.9']), $mail->id() => $row($mail, ['content' => 'x'])],
        'remove' => [$text->id()],
        'new' => [5 => ['name' => 'new', 'content' => '192.0.2.7'] + $blank, 6 => $blank],
    ]);
    check('one is wrong: nothing is saved', [true, $before], [str_contains($html, 'A record &quot;mail&quot;: '), listing('example.com')]);
    check('and all is shown as entered', [true, true, true, 1], [
        str_contains($html, 'value="192.0.2.9" name="records[' . $www->id() . '][content]" aria-label="Content" data-saved="192.0.2.1"'),
        str_contains($html, 'value="' . $text->id() . '" aria-label="Delete" checked'),
        str_contains($html, 'value="192.0.2.7" name="new[0][content]"'),
        substr_count($html, 'name="new[0][name]"') + substr_count($html, 'name="new[1][name]"'),
    ]);

    // the two swap their addresses, which needs both old ones gone first
    $html = $save([
        'records' => [
            $www->id() => $row($www, ['name' => 'mail']),
            $mail->id() => $row($mail, ['name' => 'www']),
            $mx[0]->id() => $row($mx[0], ['ttl' => '900']),
            $mx[1]->id() => $row($mx[1], ['priority' => '30']),
        ],
        'remove' => [$text->id()],
        'new' => [['name' => '@', 'type' => 'TXT', 'content' => 'one'] + $blank, ['name' => 'two', 'content' => '192.0.2.3'] + $blank],
    ]);
    check('counted', true, str_contains($html, 'Saved: 4 changed, 2 added, 1 deleted.'));
    check('saved together', ['example.com MX 10 a.example.net', 'example.com MX 30 b.example.net', 'example.com TXT one', 'mail.example.com A 192.0.2.1', 'two.example.com A 192.0.2.3', 'www.example.com A 192.0.2.2'], listing('example.com'));
    check('the changed TTL counts', 900, $one->data['example.com']['example.com MX']->ttl);
    check('one line in the log', 1, Capsule::table(Schema::AUDIT)->where('action', 'records changed')->count());

    $now = listing('example.com');
    check('somebody was faster', [true, $now], [str_contains($save(['records' => [$www->id() => $row($www, ['content' => '192.0.2.8'])], 'new' => [['name' => 'x', 'content' => '192.0.2.3'] + $blank]]), 'in the meantime'), listing('example.com')]);
    $ns = array_map(static fn (Record $r): string => $r->id(), array_filter(Dns::records(Dns::zones()->find('example.com'))->all(), static fn (Record $r): bool => $r->type === 'NS'));
    check('the last NS', true, str_contains($save(['remove' => array_values($ns)]), 'at least one NS'));
    check('not outside the zone', true, str_contains($save(['new' => [['name' => 'example.org.', 'content' => '192.0.2.3'] + $blank]]), 'not in the zone'));
    check('still the same', $now, listing('example.com'));
});

test('pages of a zone whose nameservers the provider picks', function () {
    [$one] = fresh();
    $api = new FakeCloudflare();
    $cloudflare = new Cloudflare(FakeCloudflare::CONFIG, $api);
    Dns::use(new Dns(new FakeBackends([1 => $cloudflare]), lock: Dns::instance()->lock));
    $id = domain(1, 'example.com');
    Dns::zones()->create('example.com', [Record::a('example.com', '192.0.2.1')], Owner::domain($id));
    login(1);
    Capsule::table('tbldomains')->where('id', $id)->update(['dnsmanagement' => 1, 'status' => 'Active']);
    Capsule::table('tbladdonmodules')->insert(['module' => 'dnsmanager', 'setting' => 'client_edit_ns', 'value' => 'on']);
    Dns::use(new Dns(Dns::instance()->backends, lock: Dns::instance()->lock));
    $page = clientPage(['zone' => 'example.com']);
    check('client: nameservers', [['bob.ns.cloudflare.com', 'lola.ns.cloudflare.com'], true], [$page['zoneNameservers'], str_contains($page['html'], 'exactly these nameservers')]);
    check('client: only the A record can be edited', ['A'], array_column(array_filter($page['rows'], static fn (array $row): bool => $row['editable']), 'type'));
    check('client: no TTL of a week', false, isset($page['ttls'][604800]));
    check('client: no SPF, but ALIAS', [false, true], [in_array('SPF', $page['types'], true), in_array('ALIAS', $page['types'], true)]);
    $page = clientPage(['zone' => 'example.com'], ['action' => 'add', 'zone' => 'example.com', 'name' => '@', 'type' => 'NS', 'priority' => '', 'content' => 'ns.example.net', 'ttl' => '3600']);
    check('client: a nameserver is refused', 'The nameservers of the zone cannot be changed here.', $page['error']);
    $html = adminPage(['view' => 'zone', 'zone' => 'example.com', 'tab' => 'file']);
    check('staff: nameservers, and none from a file', [true, false], [str_contains($html, 'exactly these: bob.ns.cloudflare.com, lola.ns.cloudflare.com'), str_contains($html, 'name="ns"')]);
    check('staff: DNSSEC', true, str_contains(adminPage(['view' => 'zone', 'zone' => 'example.com', 'tab' => 'dnssec']), 'Sign the zone'));
    $html = adminPage(['view' => 'zone', 'zone' => 'example.com']);
    check('staff: only the A record can be edited', 1, substr_count($html, 'name="remove[]"'));
});

test('hooks', function () {
    [$one] = fresh();
    $run = static fn (string $name, array $vars = []): mixed => $GLOBALS['hooks'][$name][0]($vars);
    $id = domain(1, 'example.com');
    $run('AfterShoppingCartCheckout', ['OrderID' => 1, 'ServiceIDs' => [], 'DomainIDs' => [$id]]);
    // FakeBackends has no table row, but Dns::available() asks the backends
    check('ordered', "domain #$id", owner('example.com'));
    check('admin tab', true, str_contains($run('AdminClientDomainsTabFields', ['id' => $id])['DNS zone'], 'view=zone&amp;zone=example.com'));
    check('service of the same name', true, str_contains($run('AdminClientServicesTabFields', ['id' => service(1, 'example.com', 1)])['DNS zone'], "belongs to domain #$id"));
    check('service without a domain', [], $run('AdminClientServicesTabFields', ['id' => service(1, '', 1)]));
    Capsule::table('tbldomains')->where('id', $id)->update(['status' => 'Cancelled']);
    $run('DomainEdit', ['userid' => 1, 'domainid' => $id]);
    check('cancelled', null, owner('example.com'));

    Dns::zones()->create('two.com', owner: Owner::domain($two = domain(1, 'two.com', 'Active')));
    $run('DomainDelete', ['userid' => 1, 'domainid' => $two]);
    check('deleted', null, owner('two.com'));
    Dns::zones()->create('three.com', owner: Owner::service($three = service(1, 'three.com', 1, 'Terminated')));
    $run('AfterCronJob');
    check('cron', null, owner('three.com'));

    $menu = (new Item())->addChild('Domains');
    login(1);
    $GLOBALS['hooks']['ClientAreaPrimaryNavbar'][0]($menu);
    check('menu', 'DNS management', $menu->getChild('Domains')->children['dnsmanager']->children['label']);
    $menu = (new Item())->addChild('Domains');
    login(null);
    $GLOBALS['hooks']['ClientAreaPrimaryNavbar'][0]($menu);
    check('not logged in', null, $menu->getChild('Domains')->getChild('dnsmanager'));

    // the Manage menu of a domain
    $manage = static function (?int $domain, array $entries = [], bool $disabled = false): ?array {
        Menu::$context['domain'] = $domain === null ? null : Capsule::table('tbldomains')->where('id', $domain)->first();
        $sidebar = (new Item())->addChild('Domain Details Management');
        foreach ($entries as $entry) {
            $sidebar->getChild('Domain Details Management')->addChild($entry)->getChild($entry)->disabled = $disabled;
        }
        $GLOBALS['hooks']['ClientAreaPrimarySidebar'][0]($sidebar);

        return $sidebar->getChild('Domain Details Management')->getChild('dnsmanager')?->children;
    };
    $four = domain(1, 'four.com', 'Active', ['dnsmanagement' => 1]);
    login(1);
    check('no zone', null, $manage($four));
    Dns::zones()->create('four.com', owner: Owner::domain($four));
    check('zone', ['DNS management', 'index.php?m=dnsmanager&zone=four.com'], [$manage($four)['label'] ?? null, $manage($four)['uri'] ?? null]);
    check('WHMCS has a link already', null, $manage($four, ['Manage DNS Host Records']));
    check('WHMCS has one that does not work, e.g. during a transfer', true, $manage($four, ['Manage DNS Host Records'], true) !== null);
    check('no domain', null, $manage(null));
    $GLOBALS['hooks']['ClientAreaPrimarySidebar'][0](new Item());
    login(1, false, 'domains');
    check('a user without the permission', null, $manage($four));
    login(2);
    check('another client', null, $manage($four));
    login(1);
    Capsule::table('tbldomains')->where('id', $four)->update(['dnsmanagement' => 0]);
    check('DNS management is off', null, $manage($four));
    Capsule::table('tbldomains')->where('id', $four)->update(['dnsmanagement' => 1]);
    settings(['domain_menu' => '']);
    check('switched off', null, $manage($four));

    Capsule::schema()->drop(Schema::ZONES);
    $GLOBALS['activity'] = [];
    check('an error stays inside', [], $run('AfterCronJob'));
    check('and is logged', 1, count($GLOBALS['activity']));
    Dns::use(null);
    Capsule::schema()->drop(Schema::BACKENDS);
    check('not set up', [], $run('DomainEdit', ['domainid' => 1]));
});

<?php
/**
 * What ties the zones to WHMCS: orders, status changes, the cron, and links to the module's pages.
 * An error here must never break a page or the cron, so every hook runs in $safely.
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

// WHMCS loads this file on every request while the addon is active: this is what makes the
// internal API (DnsManager\Dns) available to other modules.
require_once __DIR__ . '/lib/autoload.php';

use DnsManager\Automation;
use DnsManager\Client\Access;
use DnsManager\Client\Controller;
use DnsManager\Dns;
use DnsManager\Html;
use DnsManager\Lang;
use DnsManager\Name;
use DnsManager\Owner;
use DnsManager\Session;
use WHMCS\Authentication\CurrentUser;
use WHMCS\Database\Capsule;
use WHMCS\View\Menu\Item as MenuItem;

/** Wraps a hook: does nothing until the module is set up, and logs errors instead of throwing them. */
$safely = static fn (callable $hook): callable => static function (mixed $vars = null) use ($hook): mixed {
    try {
        return Dns::available() ? ($hook($vars) ?? []) : [];
    } catch (\Throwable $e) {
        logActivity('DNS Manager: hook error: ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');

        return [];
    }
};

$automation = static fn (): Automation => new Automation(Dns::instance());

add_hook('AfterShoppingCartCheckout', 50, $safely(static function (array $vars) use ($automation): void {
    $automation()->order((array) ($vars['ServiceIDs'] ?? []), (array) ($vars['DomainIDs'] ?? []));
}));

// Changes in the admin area count at once, everything else with the next cron run. The Delete hooks
// run before the row is gone.
add_hook('DomainEdit', 50, $safely(static function (array $vars) use ($automation): void {
    $automation()->sync(Owner::domain((int) $vars['domainid']));
}));
add_hook('AdminServiceEdit', 50, $safely(static function (array $vars) use ($automation): void {
    $automation()->sync(Owner::service((int) $vars['serviceid']));
}));
add_hook('DomainDelete', 50, $safely(static function (array $vars) use ($automation): void {
    $automation()->sync(Owner::domain((int) $vars['domainid']), gone: true);
}));
add_hook('ServiceDelete', 50, $safely(static function (array $vars) use ($automation): void {
    $automation()->sync(Owner::service((int) $vars['serviceid']), gone: true);
}));
add_hook('AfterCronJob', 50, $safely(static function () use ($automation): void {
    $automation()->run();
}));

// The "Manage DNS" links of the client area. Done here, as clientarea.php asks the registrar module
// before any hook of the page runs, and turns back if that has no DNS functions.
if (basename((string) ($_SERVER['SCRIPT_NAME'] ?? '')) === 'clientarea.php' && ($_GET['action'] ?? '') === 'domaindns' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET') {
    $safely(static function (): void {
        $id = (int) ($_GET['domainid'] ?? $_GET['id'] ?? 0);
        if ($id > 0 && Dns::instance()->settings->bool('replace_dns_page')) {
            Session::redirect(Controller::url(['domainid' => $id]));
        }
    })();
}

add_hook('ClientAreaPrimaryNavbar', 50, $safely(static function (MenuItem $navbar): void {
    $domains = $navbar->getChild('Domains');
    $current = new CurrentUser();
    $client = $current->client();
    if ($domains && $client && Access::canManage($current, (int) $client->id)) {
        $domains->addChild('dnsmanager', ['label' => Lang::current()->get('nav_label'), 'uri' => Controller::url(), 'order' => 15]); // below "My Domains", above the divider
    }
}));

// "DNS management" in the Manage menu of a domain that has a zone. WHMCS shows an entry of its own
// if the registrar module has DNS functions; replace_dns_page decides where that one leads. It is
// disabled for a domain that is not active, e.g. during a transfer.
add_hook('ClientAreaPrimarySidebar', 50, $safely(static function (MenuItem $sidebar): void {
    $menu = $sidebar->getChild('Domain Details Management');
    $domain = $menu ? \Menu::context('domain') : null;
    $theirs = $menu?->getChild('Manage DNS Host Records');
    if (!$domain || ($theirs && !$theirs->isDisabled()) || !Dns::instance()->settings->bool('domain_menu')) {
        return;
    }
    $current = new CurrentUser();
    $client = $current->client();
    $zone = Name::tryZone((string) $domain->domain);
    if ($client && $zone !== null && Access::canManage($current, (int) $client->id) && (new Access(Dns::instance(), (int) $client->id))->mayEdit($zone)) {
        $menu->addChild('dnsmanager', ['label' => Lang::current()->get('nav_label'), 'uri' => Controller::url(['zone' => $zone]), 'order' => 100]);
    }
}));

// "DNS zone" on the admin page of a domain and of a service
$zoneLink = static function (Owner $owner, ?string $domain): array {
    $name = Name::tryZone((string) $domain);
    if ($name === null) {
        return [];
    }
    $has = Dns::ownership()->backendId($name) !== null;
    $ours = $has && (string) Dns::ownership()->of($name) === (string) $owner;
    $url = 'addonmodules.php?module=dnsmanager&' . http_build_query($has ? ['view' => 'zone', 'zone' => $name] : ['view' => 'zones', 'q' => $name]);

    return ['DNS zone' => '<a href="' . Html::e($url) . '">' . ($has ? 'Manage' : 'None, look for it') . '</a>' . ($has && !$ours ? ' (belongs to ' . Html::e((string) Dns::ownership()->of($name)) . ')' : '')];
};
add_hook('AdminClientDomainsTabFields', 50, $safely(static function (array $vars) use ($zoneLink): array {
    return $zoneLink(Owner::domain((int) $vars['id']), Capsule::table('tbldomains')->where('id', $vars['id'])->value('domain'));
}));
add_hook('AdminClientServicesTabFields', 50, $safely(static function (array $vars) use ($zoneLink): array {
    return $zoneLink(Owner::service((int) $vars['id']), Capsule::table('tblhosting')->where('id', $vars['id'])->value('domain'));
}));

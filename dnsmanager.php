<?php
/**
 * DNS Manager: DNS zones for the clients of a WHMCS installation, on interchangeable backends
 * (PowerDNS, Amazon Route 53, Cloudflare), with an internal PHP API for other modules. See README.md.
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/lib/autoload.php';

use DnsManager\Admin\Controller as AdminController;
use DnsManager\Client\Controller as ClientController;
use DnsManager\Schema;
use DnsManager\Settings;

function dnsmanager_config()
{
    // not in dnsmanager_upgrade(): WHMCS calls that only after it has read the settings it shows
    Settings::upgrade();

    return [
        'name' => 'DNS Manager',
        'description' => 'DNS zones for clients, on interchangeable backends (PowerDNS, Amazon Route 53, Cloudflare), with an internal API for other modules.',
        'author' => 'CSB IT',
        'language' => 'english',
        'version' => '1.1.0',
        'fields' => Settings::fields(),
    ];
}

function dnsmanager_activate()
{
    try {
        Schema::install();
    } catch (\Throwable $e) {
        return ['status' => 'error', 'description' => 'The tables could not be created: ' . $e->getMessage()];
    }

    return ['status' => 'success', 'description' => 'Activated. Give your admin role access to the module, then set up the DNS server under Addons > DNS Manager.'];
}

/** After an update: tables that are new. */
function dnsmanager_upgrade($vars)
{
    Schema::install();
}

function dnsmanager_output($vars)
{
    AdminController::output($vars);
}

/** index.php?m=dnsmanager */
function dnsmanager_clientarea($vars)
{
    return ClientController::dispatch();
}

function dnsmanager_deactivate()
{
    return ['status' => 'success', 'description' => 'Deactivated. The zones on the DNS servers and the tables of the module were kept.'];
}

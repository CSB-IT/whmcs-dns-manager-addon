# DNS Manager (`dnsmanager`)

A WHMCS addon that manages the DNS zones of clients on interchangeable DNS backends, and gives other modules a PHP API to publish records (mail records for a new mailbox service, a validation record for a certificate…).

What it does:

- **Zones for orders.** Ordering a domain, or a product with a DNS template, creates the zone at checkout, so the client can prepare the records before a transfer.
- **Clean-up.** The zone of a cancelled, expired or transferred domain (each status is a switch in the settings) is taken off the DNS server at once. A copy of its records is kept for 14 days, and can be restored or downloaded as a zone file.
- **Client area page** (`index.php?m=dnsmanager`) with the client's zones, a record editor, and export and import of the zone as a file, in Chinese (simplified), Croatian, Czech, English, German, Hungarian, Italian, Polish, Romanian, Slovak, Slovenian and Spanish.
- **Admin page** with every zone: its records in one table where many can be changed, added and deleted with one save, DNSSEC, zone file export and import, and its owner. Also the templates, deleted zones and a log of the changes.
- **Import from SoluteDNS**: which zone belongs to which domain, service or client.

## Requirements

- WHMCS 9 (developed on 9.1), PHP 8.3 or 8.4 with curl, intl and simplexml
- A client theme based on Twenty-One, Nexus or Six (tested with all three)
- MySQL or MariaDB
- One or more of: PowerDNS Authoritative Server 4.3 or later with its HTTP API switched on (tested with 5.0), an Amazon Route 53 account, a Cloudflare account

## Installation

1. Download [whmcs-dns-manager-addon.zip](https://github.com/CSB-IT/whmcs-dns-manager-addon/releases/latest/download/whmcs-dns-manager-addon.zip) (the latest release) and unpack it into `modules/addons/` of WHMCS, so that the module is in `modules/addons/dnsmanager`.
2. Activate it under *System Settings > Addon Modules*, give your admin role access and check the settings.
3. Under *Addons > DNS Manager > DNS servers*, add the server: PowerDNS with its API key and your nameservers, Route 53 or Cloudflare with an account that may manage zones (see below). The settings are tested before they are saved. There can be several; new zones are created on the one that is marked for it.
4. Under *Templates*, set the records of new zones, and add a template for each product that should get a zone.

Until a DNS server is set up, the hooks do nothing.

### From version 1.0 to 1.1

The setting *Delete zones of* has become a switch for each status: Cancelled, Expired, Transferred Away, Fraud and Terminated. What was set is taken over. **Other statuses that were entered there no longer delete zones.** If the settings page was open during the update, load it again before you save it.

## Zones and WHMCS

A zone belongs to a domain, a service, a client, or nobody. A client can edit the zones of their own domains (with *DNS Management* switched on in WHMCS) and services, and zones assigned to them directly. A user of the account needs the *Manage Domain Settings* permission.

The client area has a link to the zones in the *Domains* menu, and one to the zone in the *Manage* menu of each domain that has one (setting *Link in the menu of domains*).

- **An order gives no right to the name of another client.** There is no new zone for a name that has one, that is below the zone of somebody else, that another client has as an Active domain (or a name above it), or that is a domain extension. The activity log says why.
- **An Active domain wins over an order.** If the zone belongs to a Pending domain or service, and another client has the name (or one above it) as an Active domain, the zone is deleted, and a domain of exactly that name gets a new one with the records of the template. This happens with the next cron run.
- **Zones in use are never taken away.** If the zone belongs to an Active service or directly to a client, and another client has the name as an Active domain, the *Zones* page lists it for staff to decide.
- **Before a zone is deleted**, the module looks for another domain or service of the same name. A service counts if its product has a template, or if it follows another service of the same client. The zone goes, with its records, to another client's Active domain, or to what else the client has of that name. An order of another client gets a new zone instead.
- **Clients cannot edit NS records**, only see them, unless that is switched on in the settings. The SOA record cannot be edited by anybody.
- Status changes made on the page of a domain or service count at once; all others (mass updates, cancelled orders, module commands) with the next cron run. A zone stays with its service if the service gets another domain name. Zones that belong to a client directly, or to nobody, are never deleted by themselves.
- If the DNS server cannot be reached during an order, the zone is created later (six more tries within about 40 hours).

**DNS servers may answer from their cache for some seconds after a deletion** (PowerDNS: `cache-ttl`, `query-cache-ttl`).

### Export and import

Both editors can download the zone as a zone file, and import one as a file or pasted text (up to 512 KB):

- **Merge** overwrites the records of the same name and type, and keeps all others. If a CNAME meets other records of its name, the imported ones win.
- **Replace** deletes everything that is not in the file.

An import never changes the SOA record. The NS records of the zone itself are only taken over in the admin area, when asked for; if clients cannot edit NS records, their import keeps those of subdomains as well. Types the module does not support are skipped and counted. Disabled records are exported as comments that an import understands. If any line is wrong, nothing is changed.

## Moving from SoluteDNS

The zones stay on the same PowerDNS; only the owners are imported.

1. Set up the DNS server, and copy the templates and settings by hand.
2. Stop SoluteDNS from creating and deleting zones: both modules must not do that at the same time.
3. Under *SoluteDNS import*, check the preview, above all the list of zones that will be deleted after the import, then import. This can be repeated.
4. Deactivate SoluteDNS. Its tables are only needed for the import.

## Texts

The client-facing texts are in `lang/<language>.php`; English is used for what is missing. Put your own changes in `lang/overrides/<language>.php`, which updates leave alone.

## PowerDNS

The module talks only to the HTTP API, never to PowerDNS's database. The API server has to be the one that writes the primary data; how the zones get to the other nameservers (database replication, AXFR) is up to you.

The API has no TLS of its own. Either run a PowerDNS on the WHMCS server that listens on localhost and writes to the primary database, or put a TLS proxy with an IP restriction in front of it. For the first way, `pdns.conf` needs:

```ini
local-address=127.0.0.1
local-port=5300
api=yes
api-key=<a long random string>
webserver=yes
webserver-address=127.0.0.1
webserver-port=8081
webserver-allow-from=127.0.0.1
```

If other software writes to the same database, also set `zone-cache-refresh-interval=0`.

Zones that were made without the API do not get a new SOA serial when the API changes them, and are not rectified. The SoluteDNS import switches both on; for other zones, `Dns::zones()->adopt($zone, $owner, $source)` does.

## Route 53 and Cloudflare

Both providers pick the nameservers of each zone themselves. For zones there:

- The page of the zone, for clients and for staff, shows the nameservers that the domain has to use. **The module does not set them at the registrar.** A domain only works when they are entered there.
- The SOA and NS records of the zone itself cannot be changed, not even by staff, and NS records for it in a template are left out. Those of subdomains can be changed as usual.
- There are no disabled records; an import skips them. A template with a record type that the provider does not have creates no zone, and the activity log says so.
- Changes reach the provider's nameservers within seconds, at Route 53 within about a minute. That is also true for deletions: the records are deleted first, and then the zone. If the provider refuses to delete the zone, they are written back.
- With several DNS servers, a name can have a zone on one of them only. So all of them are asked before a zone is created, and while one does not answer, new zones have to wait.
- A restored zone may get other nameservers than before.
- A very large change is sent in parts (Cloudflare: more than 200 records; Route 53: more than 500 records or 16,000 characters), and is no longer all or nothing. The error message and the log say if only a part was made.

### Route 53

Create an IAM user with an access key and these rights: `route53:ListHostedZones`, `ListHostedZonesByName`, `CreateHostedZone`, `DeleteHostedZone`, `ListResourceRecordSets`, `ChangeResourceRecordSets`, `GetDNSSEC`, and `GetReusableDelegationSet` if you use one. Public hosted zones only.

- With a [reusable delegation set](https://docs.aws.amazon.com/Route53/latest/APIReference/API_CreateReusableDelegationSet.html) all new zones get the same four nameservers, which can then be the default nameservers of WHMCS. AWS allows 100 zones for each set, and 500 for each account, until you ask for more.
- Aliases to AWS resources and records with a routing policy are listed with the type `AWS`. They can only be changed in AWS, and are not restored with a deleted zone.
- There is no ALIAS record.
- The module does not sign zones there. A zone that was signed in AWS can only be deleted after signing has been switched off there.
- AWS charges for each zone.

### Cloudflare

Create an API token for all zones of the account, with the rights to edit zones and to edit DNS (*Zone > Zone > Edit*, *Zone > DNS > Edit*).

- **Cloudflare only takes domains that are registered.** For a new domain the zone cannot be created at checkout; the module tries again for about 40 hours, so it is created once the domain is registered. Zones of subdomains need an Enterprise plan.
- On the free plan, Cloudflare deletes a zone that does not get its nameservers within 28 days, or that has lost them for 7 days. The module does not notice that and has no copy of the records. The client can create the zone of a domain again, with the records of the template.
- Cloudflare takes at most 25 new domains in 10 minutes. An account with more than 50 domains gets no more while more of them are pending than active. Mind that when you move many zones there.
- New records are "DNS only". A record that was set to "proxied" in Cloudflare stays so when its content is changed, but the module does not show or change that, and cannot change its TTL.
- An ALIAS is possible for the zone itself only; it is a CNAME there, which Cloudflare flattens.
- TTLs go up to one day; longer ones are shortened.
- Record types that the module does not support, and Cloudflare's own settings (proxying, comments, tags, rules), are not restored with a deleted zone.

## Internal API

Available to every module and hook while the addon is active:

```php
use DnsManager\Dns;
use DnsManager\Record;

if (class_exists(Dns::class) && Dns::available()) {
    $zone = Dns::zones()->findFor('mail.example.com');   // the zone that answers for the name, or null
    if ($zone !== null) {
        $result = Dns::records($zone)->ensure([
            Record::mx('example.com', 10, 'mail.example.net'),
            Record::txt('_dmarc.example.com', 'v=DMARC1; p=none'),
        ], 'mymodule');
    }
}
```

| Call | What it does |
|---|---|
| `Dns::zones()->find($name)` | the zone of exactly this name, or `null` |
| `Dns::zones()->findFor($name)` | the zone a name is answered from: its own or the nearest parent's, or `null` |
| `Dns::zones()->create($name, $records, $owner, $source)` | a zone with SOA, NS and the given records; a fifth argument chooses the server by its ID |
| `Dns::zones()->refusal($name, $clientId)` | why the client cannot get a new zone of this name, or `null`; ask before `create()` for a client |
| `Dns::zones()->delete($zone, $reason, $source)` | takes the zone off the server at once and keeps a copy for some days (setting) |
| `Dns::zones()->restore($snapshotId)` | brings a deleted zone back |
| `Dns::zones()->export($zone)` | the zone file |
| `Dns::zones()->nameservers($zone)` | the zone's NS records |
| `Dns::records($zone)->all()` | every record |
| `Dns::records($zone)->ensure($records, $source)` | adds what is missing; safe to repeat. Existing records are never changed: a CNAME at the name, or another MX, SPF, DKIM or DMARC record, is returned as a conflict, also within one call: a second MX has to be added with `add()` |
| `Dns::records($zone)->put($record, $source)` | makes the record the only one of its name and type |
| `Dns::records($zone)->add()`, `edit()`, `remove()`, `change()`, `merge()`, `replace()` | for editors: all of the change or an exception |
| `Dns::ownership()->clientOf($zoneName)` | the client who has the zone now |
| `Dns::ownership()->hasActiveDomain($clientId, $zoneName)` | whether the client has the name as an Active domain |
| `Dns::dnssec($zone)`, `enableDnssec()`, `disableDnssec()` | signing, with the DS records for the registry |

- **Names** are fully qualified. IDNs may be given in UTF-8 or punycode.
- **TXT** contents are the plain text, up to 4096 bytes: no quotes, no splitting into strings. **MX** and **SRV** contents start with the priority.
- **`null` means that the zone does not exist.** If a backend cannot be asked, the call throws.
- **Record ids** (`Record::id()`) are made from the record itself, so editing a record that somebody has changed in the meantime fails instead of overwriting the change.
- All records of one name and type share a TTL.

Exceptions are below `DnsManager\Exception\DnsException`: `BackendUnavailable` (try again later), `BackendRejected`, `ValidationException` (with a `reason` code and the `field`), `ZoneExists`, `ZoneNotFound`, `RecordNotFound`.

The API does not check whether the caller may touch a zone. A module that acts for a client has to ask `Dns::ownership()` first: the domain name of a service is typed in by the client and proves nothing.

## Another backend

Implement `DnsManager\Backend\Backend` (and `DnssecBackend` if it signs zones), add it to `Backends::TYPES`, and run `backendContract()` of `tests/contract.php` on it.

## Tests

```sh
composer install -d tests
php tests/run.php          # offline
tests/integration.sh       # PowerDNS, MariaDB and an AWS emulator in Docker
```

The offline tests run Cloudflare against an imitation of its API. To test against real accounts, see the top of `tests/integration.php`.

## License

GPL-3.0, see [LICENSE](LICENSE).

<?php

namespace DnsManager;

use WHMCS\Database\Capsule;

/** The addon's settings (Setup > Addon Modules). */
final class Settings
{
    public const MODULE = 'dnsmanager';

    /** @var array<string, string>|null */
    private ?array $values = null;

    /** @return array<string, array> for dnsmanager_config() */
    public static function fields(): array
    {
        $number = static fn (string $name, int $default, string $description): array => [
            'FriendlyName' => $name, 'Type' => 'text', 'Size' => '8', 'Default' => (string) $default, 'Description' => $description,
        ];

        $switch = static fn (string $name, bool $default, string $description): array => [
            'FriendlyName' => $name, 'Type' => 'yesno', 'Default' => $default ? 'on' : '', 'Description' => $description,
        ];

        return [
            'auto_create' => $switch('Create zones for orders', true, 'Create the zone when a domain, or a product with a DNS template, is ordered.'),
            'skip_with_product' => $switch('Leave other products alone', true, 'No zone for a domain that is ordered together with a product for the same domain, if none of those products has a DNS template (its DNS is hosted elsewhere, e.g. on cPanel).'),
            'enable_dnsmanagement' => $switch('Enable DNS management', true, 'Turn on "DNS Management" of the domain in WHMCS when its zone is created for an order.'),
            'delete_statuses' => [
                'FriendlyName' => 'Delete zones of',
                'Type' => 'text',
                'Size' => '60',
                'Default' => 'Expired, Cancelled, Transferred Away, Terminated, Fraud',
                'Description' => 'Domain and service statuses, comma separated. The zone is taken off the DNS server at once. Empty: never.',
            ],
            'delete_missing' => $switch('Delete zones of deleted items', true, 'Also when the domain or service itself is deleted from WHMCS.'),
            'replace_dns_page' => $switch('Replace the DNS page of domains', true, 'The "Manage DNS" links of the client area open this module instead of the DNS editor of the registrar module.'),
            'client_edit_ns' => $switch('Clients can edit NS records', false, 'Otherwise clients see them, but cannot add, change, delete or import them. Nobody can edit the SOA record.'),
            'client_dnssec' => $switch('Clients can switch DNSSEC', false, 'Clients always see the DNSSEC data of a signed zone. With this they can also sign a zone, and stop it.'),
            'hostmaster' => [
                'FriendlyName' => 'SOA hostmaster',
                'Type' => 'text',
                'Size' => '40',
                'Default' => 'hostmaster.{domain}',
                'Description' => 'E-mail address or name for the SOA record of new zones. {domain} is the zone.',
            ],
            'soa_refresh' => $number('SOA refresh', 3600, 'seconds'),
            'soa_retry' => $number('SOA retry', 900, 'seconds'),
            'soa_expire' => $number('SOA expire', 604800, 'seconds'),
            'soa_minimum' => $number('SOA minimum', 3600, 'seconds: how long resolvers remember that a name does not exist'),
            'default_ttl' => $number('Default TTL', Record::DEFAULT_TTL, 'seconds (' . Record::MIN_TTL . '–' . Record::MAX_TTL . '), for the SOA and NS records of new zones'),
            'snapshot_days' => $number('Keep deleted zones', 14, 'days. A copy of the records of a deleted zone is kept this long, then it is erased. 0: no copy.'),
        ];
    }

    public function int(string $key): int
    {
        $value = $this->string($key);

        $number = ctype_digit($value) ? (int) $value : (int) self::fields()[$key]['Default'];

        // no zone could be created with a TTL that no record may have
        return $key === 'default_ttl' ? max(Record::MIN_TTL, min(Record::MAX_TTL, $number)) : $number;
    }

    public function string(string $key): string
    {
        $this->load();
        $value = trim((string) ($this->values[$key] ?? ''));

        return $value === '' ? self::fields()[$key]['Default'] : $value;
    }

    public function bool(string $key): bool
    {
        $this->load();

        // WHMCS stores a cleared box as an empty value
        return ($this->values[$key] ?? self::fields()[$key]['Default']) === 'on';
    }

    /** @return list<string> an empty field is an empty list, not the default */
    public function list(string $key): array
    {
        $this->load();

        return array_values(array_filter(array_map('trim', explode(',', $this->values[$key] ?? self::fields()[$key]['Default'])), 'strlen'));
    }

    private function load(): void
    {
        $this->values ??= Capsule::table('tbladdonmodules')->where('module', self::MODULE)->pluck('value', 'setting')->all();
    }

    /** The SOA record of a new zone, in presentation form. */
    public function soa(string $zone, string $primary): string
    {
        $hostmaster = str_replace('{domain}', $zone, $this->string('hostmaster'));
        if (str_contains($hostmaster, '@')) {
            [$user, $host] = explode('@', $hostmaster, 2);
            $hostmaster = str_replace('.', '\\.', $user) . '.' . $host;
        }

        return sprintf(
            '%s. %s. %s %d %d %d %d',
            $primary,
            rtrim($hostmaster, '.'),
            gmdate('Ymd') . '01',
            $this->int('soa_refresh'),
            $this->int('soa_retry'),
            $this->int('soa_expire'),
            $this->int('soa_minimum')
        );
    }
}

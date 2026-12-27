<?php

namespace DnsManager\Backend;

use DnsManager\Exception\BackendRejected;
use DnsManager\Exception\BackendUnavailable;
use DnsManager\Exception\ZoneExists;
use DnsManager\Exception\ZoneIncomplete;
use DnsManager\Exception\ZoneNotFound;
use DnsManager\Http\CurlTransport;
use DnsManager\Http\Transport;
use DnsManager\Name;
use DnsManager\Rdata;
use DnsManager\Record;
use DnsManager\RecordSet;

/**
 * Cloudflare, zones with the full setup only. New records are "DNS only"; a proxied record stays
 * proxied when its content is changed. An ALIAS of the zone itself is a CNAME there, which
 * Cloudflare flattens.
 */
final class Cloudflare implements DnssecBackend
{
    private const API = 'https://api.cloudflare.com/client/v4';

    private const TYPES = ['A', 'AAAA', 'ALIAS', 'CAA', 'CNAME', 'HTTPS', 'MX', 'NS', 'PTR', 'SRV', 'SSHFP', 'SVCB', 'TLSA', 'TXT'];

    private const MAX_TTL = 86400;

    /** The TTL "1" means "automatic", which is answered as this. */
    private const AUTO_TTL = 300;

    private const NAMESERVER_TTL = 86400;

    /** What a record can be written with. */
    private const WRITABLE = ['type', 'name', 'content', 'data', 'priority', 'ttl', 'proxied', 'comment', 'tags', 'settings'];

    /** Changes in one request on the free plan; the others allow more. */
    private const BATCH = 200;

    /** The fields of the types that are written as "data", in the order of a zone file. */
    private const DATA = [
        'CAA' => ['flags', 'tag', 'value'],
        'HTTPS' => ['priority', 'target', 'value'],
        'SRV' => ['priority', 'weight', 'port', 'target'],
        'SSHFP' => ['algorithm', 'type', 'fingerprint'],
        'SVCB' => ['priority', 'target', 'value'],
        'TLSA' => ['usage', 'selector', 'matching_type', 'certificate'],
    ];

    /** @param array{api_token: string, account_id: string} $config */
    public function __construct(private readonly array $config, private readonly Transport $http = new CurlTransport())
    {
    }

    public static function label(): string
    {
        return 'Cloudflare';
    }

    public static function fields(): array
    {
        return [
            'api_token' => ['label' => 'API token', 'help' => 'with the rights listed in the README', 'default' => '', 'secret' => true],
            'account_id' => ['label' => 'Account ID', 'help' => '32 characters, on the overview page of the account', 'default' => '', 'secret' => false],
        ];
    }

    public function capabilities(): Capabilities
    {
        return new Capabilities(self::TYPES, dnssec: true, assignsNameservers: true, immediate: false, disabledRecords: false, maxTtl: self::MAX_TTL, otherTypes: [], aliasOfZoneOnly: true);
    }

    public function findZone(string $name): ?RemoteZone
    {
        // an IDN is stored as Unicode, and perhaps only found as that
        foreach (array_unique([Name::unicode($name), $name]) as $asked) {
            foreach ($this->list('/zones', ['name' => $asked, 'account.id' => $this->config['account_id'], 'per_page' => '50']) as $zone) {
                $remote = self::remote($zone);
                if ($remote !== null && $remote->name === $name) {
                    return $remote;
                }
            }
        }

        return null;
    }

    public function zones(): array
    {
        return array_values(array_filter(array_map(self::remote(...), $this->list('/zones', ['account.id' => $this->config['account_id'], 'per_page' => '50']))));
    }

    public function createZone(string $name, array $sets): RemoteZone
    {
        try {
            $answer = $this->request('POST', '/zones', ['name' => $name, 'account' => ['id' => $this->config['account_id']], 'type' => 'full']);
        } catch (BackendRejected $e) {
            throw $this->findZone($name) === null ? $e : new ZoneExists("Cloudflare already has the zone $name", 0, $e);
        }
        $zone = self::remote($answer['result'] ?? []) ?? throw new BackendUnavailable("Cloudflare did not say what the new zone $name is");
        try {
            $records = array_merge(...array_map(static fn (RecordSet $set): array => array_values($set->records), array_values($sets)));
            $this->change($zone, ['posts' => array_map(static fn (Record $record): array => self::row($record, $zone), $records)]);
        } catch (BackendRejected $e) {
            $this->deleteZone($zone);
            throw $e;
        } catch (BackendUnavailable | ZoneNotFound $e) {
            throw new ZoneIncomplete($e->getMessage(), 0, $e);
        }

        return $zone;
    }

    public function deleteZone(RemoteZone $zone): void
    {
        try {
            $rows = $this->records($zone);
            try {
                $this->empty($zone, $rows);
                $this->request('DELETE', '/zones/' . $zone->id, zone: $zone);
            } catch (BackendRejected | BackendUnavailable $e) {
                $this->putBack($zone, $rows);
                throw $e;
            }
        } catch (ZoneNotFound) {
            // gone already
        }
    }

    /**
     * Cloudflare's nameservers go on answering for a deleted zone for up to a week, so its records go first.
     *
     * @param list<array> $rows
     */
    private function empty(RemoteZone $zone, array $rows): void
    {
        try {
            $this->change($zone, ['deletes' => array_map(static fn (array $row): array => ['id' => $row['id']], $rows)]);
        } catch (BackendRejected) {
            // some records belong to a service of Cloudflare; the zone can be deleted with them
        }
    }

    /**
     * After a deletion that failed: a zone that stays must not stay empty.
     *
     * @param list<array> $rows
     */
    private function putBack(RemoteZone $zone, array $rows): void
    {
        try {
            $present = array_column($this->records($zone), null, 'id');
            $missing = array_values(array_filter($rows, static fn (array $row): bool => !isset($present[$row['id']])));
            $this->change($zone, ['posts' => array_map(static function (array $row): array {
                $row = array_filter(array_intersect_key($row, array_flip(self::WRITABLE)), static fn (mixed $value): bool => $value !== null && $value !== []);

                return isset($row['data']) ? array_diff_key($row, ['content' => '']) : $row;
            }, $missing)]);
        } catch (BackendRejected | BackendUnavailable) {
            // the reason why the deletion failed says more; the records are in the copy of the zone
        }
    }

    public function recordSets(RemoteZone $zone): array
    {
        // the zone's own nameservers are not among its records
        $records = array_map(static fn (string $ns): Record => Record::stored($zone->name, 'NS', $ns, self::NAMESERVER_TTL), $zone->nameservers);
        foreach ($this->records($zone) as $row) {
            $records[] = self::record($row, $zone);
        }

        return array_values(RecordSet::group($records));
    }

    public function apply(RemoteZone $zone, array $sets): void
    {
        $present = [];
        foreach ($this->records($zone) as $row) {
            $record = self::record($row, $zone);
            $present[RecordSet::key($record->name, $record->type)][$record->id()] = $row;
        }
        $deletes = $patches = $posts = [];
        foreach ($sets as $set) {
            $old = $present[RecordSet::key($set->name, $set->type)] ?? [];
            $new = [];
            foreach ($set->records as $record) {
                $row = $old[$record->id()] ?? null;
                if ($row === null) {
                    $new[] = self::row($record, $zone);
                } elseif (empty($row['proxied']) && self::ttl($row) !== min($set->ttl, self::MAX_TTL)) {
                    $patches[] = ['id' => $row['id'], 'ttl' => min($set->ttl, self::MAX_TTL)];
                }
                unset($old[$record->id()]);
            }
            // changed in place, so that what only Cloudflare knows of a record stays (proxied, comment, tags)
            foreach ($old as $row) {
                $change = array_shift($new);
                if ($change === null) {
                    $deletes[] = ['id' => $row['id']];
                } else {
                    $patches[] = ['id' => $row['id']] + (empty($row['proxied']) ? $change : array_diff_key($change, ['ttl' => 0]));
                }
            }
            array_push($posts, ...$new);
        }
        $this->change($zone, ['deletes' => $deletes, 'patches' => $patches, 'posts' => $posts]);
    }

    public function adoptZone(RemoteZone $zone): void
    {
        // Cloudflare treats all zones the same
    }

    public function check(): void
    {
        if (!preg_match('/^[0-9a-f]{32}$/', $this->config['account_id'])) {
            throw new BackendRejected('The account ID of Cloudflare has 32 characters (0-9, a-f)');
        }
        $this->request('GET', '/zones?' . http_build_query(['account.id' => $this->config['account_id'], 'per_page' => '5']));
    }

    public function dnssec(RemoteZone $zone): DnssecStatus
    {
        return self::status($this->request('GET', "/zones/{$zone->id}/dnssec", zone: $zone)['result'] ?? []);
    }

    public function enableDnssec(RemoteZone $zone): DnssecStatus
    {
        $status = $this->dnssec($zone);

        return $status->enabled ? $status : self::status($this->request('PATCH', "/zones/{$zone->id}/dnssec", ['status' => 'active'], $zone)['result'] ?? []);
    }

    public function disableDnssec(RemoteZone $zone): void
    {
        $this->request('PATCH', "/zones/{$zone->id}/dnssec", ['status' => 'disabled'], $zone);
    }

    private static function status(array $dnssec): DnssecStatus
    {
        // "pending": signed, but the registry has no DS record yet
        if (!in_array($dnssec['status'] ?? '', ['active', 'pending'], true)) {
            return new DnssecStatus(false);
        }
        $key = [
            'type' => 'KSK',
            'algorithm' => (string) ($dnssec['algorithm'] ?? ''),
            'dnskey' => implode(' ', [$dnssec['flags'] ?? 257, 3, $dnssec['algorithm'] ?? '', $dnssec['public_key'] ?? '']),
        ];

        return new DnssecStatus(true, empty($dnssec['public_key']) ? [] : [$key], empty($dnssec['digest']) ? [] : [
            strtolower(implode(' ', [$dnssec['key_tag'] ?? '', $dnssec['algorithm'] ?? '', $dnssec['digest_type'] ?? '', $dnssec['digest']])),
        ]);
    }

    /** @return RemoteZone|null null for zones whose DNS is not hosted at Cloudflare (CNAME setup, secondary) */
    private static function remote(array $zone): ?RemoteZone
    {
        if (!isset($zone['id'], $zone['name']) || ($zone['type'] ?? 'full') !== 'full') {
            return null;
        }
        $nameservers = ($zone['vanity_name_servers'] ?? []) ?: ($zone['name_servers'] ?? []);

        return new RemoteZone(Name::tryZone($zone['name']) ?? Name::canonical($zone['name']), $zone['id'], array_map(Name::canonical(...), $nameservers ?: []));
    }

    /** @return list<array> the records as the API has them */
    private function records(RemoteZone $zone): array
    {
        return $this->list("/zones/{$zone->id}/dns_records", ['per_page' => '5000'], $zone);
    }

    private static function record(array $row, RemoteZone $zone): Record
    {
        $type = (string) $row['type'];
        $content = (string) ($row['content'] ?? '');
        $data = $row['data'] ?? [];
        if ($type === 'MX') {
            $content = ($row['priority'] ?? 0) . ' ' . $content;
        } elseif (isset(self::DATA[$type]) && $data) {
            if ($type === 'CAA') {
                $data['value'] = Rdata::quote((string) ($data['value'] ?? ''));
            }
            $content = trim(implode(' ', array_map(static fn (string $field): string => (string) ($data[$field] ?? ''), self::DATA[$type])));
        }
        $apex = Name::canonical($row['name']) === $zone->name;

        return Record::stored($row['name'], $type === 'CNAME' && $apex ? 'ALIAS' : $type, $content, self::ttl($row));
    }

    private static function ttl(array $row): int
    {
        $ttl = (int) ($row['ttl'] ?? 1);

        return $ttl === 1 ? self::AUTO_TTL : $ttl;
    }

    /** The record as the API wants it. */
    private static function row(Record $record, RemoteZone $zone): array
    {
        if ($record->type === 'ALIAS' && $record->name !== $zone->name) {
            throw new BackendRejected("Cloudflare can have an ALIAS only for the zone itself, use a CNAME for {$record->name}");
        }
        $row = [
            'type' => $record->type === 'ALIAS' ? 'CNAME' : $record->type,
            'name' => $record->name,
            'ttl' => min($record->ttl, self::MAX_TTL),
        ];
        if ($record->type === 'MX') {
            [$priority, $host] = explode(' ', $record->content, 2);

            return $row + ['priority' => (int) $priority, 'content' => $host];
        }
        if (isset(self::DATA[$record->type])) {
            $fields = self::DATA[$record->type];
            $canonical = $record->type === 'HTTPS' || $record->type === 'SVCB' ? Rdata::quoteParameters($record->content) : $record->content;
            $values = array_pad(explode(' ', $canonical, count($fields)), count($fields), '');
            if ($record->type === 'CAA') {
                $values[2] = Rdata::unquote($values[2]);
            }

            return $row + ['data' => array_combine($fields, array_map(
                static fn (string $value, string $field): string|int => ctype_digit($value) && !in_array($field, ['value', 'certificate', 'fingerprint'], true) ? (int) $value : $value,
                $values,
                $fields
            ))];
        }

        return $row + ['content' => $record->type === 'TXT' ? $record->presentation() : $record->content];
    }

    /**
     * Sends the changes as one transaction if they fit into one request.
     *
     * @param array{deletes?: list<array>, patches?: list<array>, posts?: list<array>} $changes
     */
    private function change(RemoteZone $zone, array $changes): void
    {
        // in the order in which Cloudflare carries them out: a CNAME may take the place of deleted records
        $all = [];
        foreach ($changes as $kind => $rows) {
            foreach ($rows as $row) {
                $all[] = [$kind, $row];
            }
        }
        foreach (array_chunk($all, self::BATCH) as $i => $chunk) {
            $batch = [];
            foreach ($chunk as [$kind, $row]) {
                $batch[$kind][] = $row;
            }
            try {
                $this->request('POST', "/zones/{$zone->id}/dns_records/batch", $batch, $zone);
            } catch (BackendRejected | BackendUnavailable $e) {
                if ($i === 0) {
                    throw $e;
                }
                $error = new ($e::class)($e->getMessage() . ' (a part of the change was made before)', 0, $e);
                $error->partly = true;
                throw $error;
            }
        }
    }

    /**
     * @param array<string, string> $query
     * @return list<array> the rows of all pages
     */
    private function list(string $path, array $query, ?RemoteZone $zone = null): array
    {
        $rows = [];
        $page = 0;
        do {
            $answer = $this->request('GET', $path . '?' . http_build_query($query + ['page' => ++$page]), zone: $zone);
            if (!is_array($answer['result'] ?? null) || !isset($answer['result_info']['total_pages'])) {
                throw new BackendUnavailable('Cloudflare did not answer with a list');
            }
            array_push($rows, ...$answer['result']);
        } while ($page < $answer['result_info']['total_pages']);

        return $rows;
    }

    private function request(string $method, string $path, ?array $body = null, ?RemoteZone $zone = null): array
    {
        $response = $this->http->send(
            $method,
            self::API . $path,
            ['Authorization' => 'Bearer ' . $this->config['api_token'], 'Accept' => 'application/json', 'Content-Type' => 'application/json'],
            $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)
        );
        $answer = $response->json() ?? [];
        if ($response->status >= 200 && $response->status < 300 && ($answer['success'] ?? false) === true) {
            return $answer;
        }
        $errors = array_filter((array) ($answer['errors'] ?? []), is_array(...));
        // a zone that is gone is answered like one the token has no right to; but this one was listed before
        if ($zone !== null && in_array($response->status, [400, 403, 404], true) && $this->findZone($zone->name)?->id !== $zone->id) {
            throw new ZoneNotFound("Cloudflare has no zone {$zone->name}");
        }
        $errors = array_map(static fn (array $error): string => ($error['code'] ?? '') . ' ' . ($error['message'] ?? ''), $errors);
        $message = "Cloudflare answered {$response->status}" . ($errors ? ': ' . implode('; ', $errors) : '');
        if (in_array($response->status, [400, 404, 409, 422], true)) {
            throw new BackendRejected($message);
        }

        throw new BackendUnavailable($message);
    }
}

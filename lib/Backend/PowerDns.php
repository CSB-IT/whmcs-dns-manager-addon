<?php

namespace DnsManager\Backend;

use DnsManager\Exception\BackendRejected;
use DnsManager\Exception\BackendUnavailable;
use DnsManager\Exception\ZoneExists;
use DnsManager\Exception\ZoneNotFound;
use DnsManager\Http\CurlTransport;
use DnsManager\Http\Response;
use DnsManager\Http\Transport;
use DnsManager\Name;
use DnsManager\Rdata;
use DnsManager\Record;
use DnsManager\RecordSet;

/**
 * PowerDNS Authoritative Server 4.3+ over its HTTP API. The API server has to write to the primary
 * database; how the zones get to the other nameservers is PowerDNS's or the database's business.
 */
final class PowerDns implements DnssecBackend
{
    private readonly string $base;

    /** @param array{url: string, api_key: string, server_id?: string, kind?: string, nsec3param?: string} $config */
    public function __construct(private readonly array $config, private readonly Transport $http = new CurlTransport())
    {
        $this->base = rtrim($config['url'], '/') . '/api/v1/servers/' . rawurlencode($config['server_id'] ?? 'localhost');
    }

    public static function label(): string
    {
        return 'PowerDNS';
    }

    public static function fields(): array
    {
        return [
            'url' => ['label' => 'API address', 'help' => 'e.g. http://127.0.0.1:8081', 'default' => 'http://127.0.0.1:8081', 'secret' => false],
            'api_key' => ['label' => 'API key', 'help' => 'api-key of pdns.conf', 'default' => '', 'secret' => true],
            'server_id' => ['label' => 'Server ID', 'help' => 'localhost, unless you use a proxy that has more servers', 'default' => 'localhost', 'secret' => false],
            'kind' => ['label' => 'Zone kind', 'help' => 'Native (database replication) or Master (AXFR to the secondaries), for new zones', 'default' => 'Native', 'secret' => false, 'options' => ['Native', 'Master']],
        ];
    }

    public function capabilities(): Capabilities
    {
        return new Capabilities(Rdata::TYPES, dnssec: true, assignsNameservers: false, immediate: true);
    }

    public function findZone(string $name): ?RemoteZone
    {
        $query = http_build_query(['zone' => $name . '.', 'dnssec' => 'false']);
        foreach ($this->list('/zones?' . $query) as $zone) {
            if (Name::canonical((string) ($zone['name'] ?? '')) === $name) {
                return new RemoteZone($name, (string) $zone['id']);
            }
        }

        return null;
    }

    public function zones(): array
    {
        return array_map(
            static fn (array $zone): RemoteZone => new RemoteZone(Name::canonical((string) $zone['name']), (string) $zone['id']),
            $this->list('/zones?dnssec=false')
        );
    }

    public function createZone(string $name, array $sets): RemoteZone
    {
        $response = $this->request('POST', '/zones?rrsets=false', [
            'name' => $name . '.',
            'kind' => $this->config['kind'] ?? 'Native',
            'nameservers' => [],
            'soa_edit_api' => 'DEFAULT',
            'api_rectify' => true,
            'rrsets' => array_map($this->rrset(...), array_values($sets)),
        ]);
        if ($response->status === 409) {
            throw new ZoneExists("PowerDNS already has the zone $name");
        }
        $this->expect($response, 201);

        return new RemoteZone($name, (string) ($response->json()['id'] ?? $name . '.'));
    }

    public function deleteZone(RemoteZone $zone): void
    {
        $response = $this->request('DELETE', $this->path($zone));
        if ($response->status !== 404) {
            $this->expect($response, 204);
        }
    }

    public function recordSets(RemoteZone $zone): array
    {
        $rrsets = $this->expect($this->request('GET', $this->path($zone)), 200, $zone)->json()['rrsets'] ?? null;
        if (!is_array($rrsets)) {
            throw new BackendUnavailable("PowerDNS did not list the records of {$zone->name}");
        }

        return array_map(static function (array $rrset): RecordSet {
            $ttl = (int) ($rrset['ttl'] ?? 0);

            return new RecordSet(Name::canonical($rrset['name']), $rrset['type'], $ttl, array_map(
                static fn (array $record): Record => Record::stored($rrset['name'], $rrset['type'], $record['content'], $ttl, !empty($record['disabled'])),
                $rrset['records'] ?? []
            ));
        }, array_values($rrsets));
    }

    public function apply(RemoteZone $zone, array $sets): void
    {
        // deletions first: a CNAME may take the place of the records deleted in the same request
        usort($sets, static fn (RecordSet $a, RecordSet $b): int => (bool) $a->records <=> (bool) $b->records);
        $rrsets = array_map(
            fn (RecordSet $set): array => $this->rrset($set) + ['changetype' => $set->records ? 'REPLACE' : 'DELETE'],
            $sets
        );
        $this->expect($this->request('PATCH', $this->path($zone), ['rrsets' => $rrsets]), 204, $zone);
    }

    public function adoptZone(RemoteZone $zone): void
    {
        $this->expect($this->request('PUT', $this->path($zone), ['soa_edit_api' => 'DEFAULT', 'api_rectify' => true]), 204, $zone);
    }

    public function check(): void
    {
        $server = $this->expect($this->request('GET', ''), 200)->json();
        if (($server['daemon_type'] ?? '') !== 'authoritative') {
            throw new BackendRejected('This is not the API of a PowerDNS Authoritative Server');
        }
    }

    public function dnssec(RemoteZone $zone): DnssecStatus
    {
        $keys = $this->expect($this->request('GET', $this->path($zone) . '/cryptokeys'), 200, $zone)->json() ?? [];
        $active = array_values(array_filter($keys, static fn (array $key): bool => !empty($key['active'])));

        return new DnssecStatus(
            (bool) $active,
            array_map(static fn (array $key): array => [
                'type' => strtoupper((string) ($key['keytype'] ?? '')),
                'algorithm' => (string) ($key['algorithm'] ?? ''),
                'dnskey' => (string) ($key['dnskey'] ?? ''),
            ], $active),
            array_values(array_unique(array_merge(...array_map(static fn (array $key): array => $key['ds'] ?? [], $active))))
        );
    }

    public function enableDnssec(RemoteZone $zone): DnssecStatus
    {
        $status = $this->dnssec($zone);
        if ($status->enabled) {
            return $status;
        }
        $settings = ['dnssec' => true];
        if (($this->config['nsec3param'] ?? '') !== '') {
            $settings['nsec3param'] = $this->config['nsec3param'];
        }
        $this->expect($this->request('PUT', $this->path($zone), $settings), 204, $zone);

        return $this->dnssec($zone);
    }

    public function disableDnssec(RemoteZone $zone): void
    {
        $this->expect($this->request('PUT', $this->path($zone), ['dnssec' => false]), 204, $zone);
    }

    private function rrset(RecordSet $set): array
    {
        return [
            'name' => $set->name . '.',
            'type' => $set->type,
            'ttl' => $set->ttl,
            'records' => array_map(static fn (Record $record): array => [
                'content' => $record->presentation(),
                'disabled' => $record->disabled,
            ], $set->records),
        ];
    }

    private function path(RemoteZone $zone): string
    {
        // the id comes from the API, already in the form it wants in a path
        return '/zones/' . $zone->id;
    }

    /** @return list<array> */
    private function list(string $path): array
    {
        $list = $this->expect($this->request('GET', $path), 200)->json();
        if ($list === null || !array_is_list($list)) {
            throw new BackendUnavailable('PowerDNS did not answer with a list of zones');
        }

        return $list;
    }

    private function request(string $method, string $path, ?array $body = null): Response
    {
        return $this->http->send(
            $method,
            $this->base . $path,
            ['X-API-Key' => $this->config['api_key'], 'Accept' => 'application/json', 'Content-Type' => 'application/json'],
            $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)
        );
    }

    private function expect(Response $response, int $status, ?RemoteZone $zone = null): Response
    {
        if ($response->status === $status) {
            return $response;
        }
        if ($response->status === 404 && $zone !== null) {
            throw new ZoneNotFound("PowerDNS has no zone {$zone->name}");
        }
        $error = $response->json()['error'] ?? null;
        $message = 'PowerDNS answered ' . $response->status . (is_string($error) ? ': ' . $error : '');
        if (in_array($response->status, [400, 409, 422], true)) {
            throw new BackendRejected($message);
        }

        throw new BackendUnavailable($message);
    }
}

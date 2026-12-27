<?php

use DnsManager\Http\Response;
use DnsManager\Http\Transport;

/** The part of the Cloudflare API that the module uses, as its documentation describes it. */
final class FakeCloudflare implements Transport
{
    public const CONFIG = ['api_token' => 'token', 'account_id' => '0123456789abcdef0123456789abcdef'];

    /** @var array<string, array> by id */
    public array $zones = [];
    /** @var array<string, array<string, array>> by zone and record id */
    public array $records = [];
    /** @var list<string> */
    public array $log = [];
    /** @var list<array> the bodies of the batches */
    public array $batches = [];
    /** Answers the request with this number, counted from now on, with a 429 */
    public ?int $blockAt = null;
    /** The beginning of the requests that are refused */
    public ?string $refuse = null;
    private int $ids = 0;

    public function send(string $method, string $url, array $headers = [], ?string $body = null): Response
    {
        $path = substr($url, strlen('https://api.cloudflare.com/client/v4'));
        $this->log[] = "$method " . strtok($path, '?');
        if ($this->blockAt !== null && --$this->blockAt <= 0) {
            return self::error(429, 10429, 'Rate limited');
        }
        if (($headers['Authorization'] ?? '') !== 'Bearer token') {
            return self::error(401, 10000, 'Authentication error');
        }
        parse_str((string) parse_url($path, PHP_URL_QUERY), $query);
        $parts = explode('/', trim(strtok($path, '?'), '/'));
        $data = $body === null ? [] : json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        $zone = $parts[1] ?? null;
        if ($zone !== null && !isset($this->zones[$zone])) {
            return self::error(403, 10000, 'Authentication error');
        }
        if ($this->refuse !== null && str_starts_with("$method $path", $this->refuse)) {
            return self::error(400, 1000, 'Refused');
        }

        return match ("$method " . ($zone === null ? 'zones' : implode('/', array_slice($parts, 2)))) {
            // PHP turns the dot of "account.id" into an underscore
            'GET zones' => self::page(array_filter($this->zones, static fn (array $z): bool => $z['account']['id'] === $query['account_id'] && $z['name'] === ($query['name'] ?? $z['name'])), $query),
            'POST zones' => $this->create($data),
            'DELETE ' => $this->delete($zone),
            'GET dns_records' => self::page($this->records[$zone], $query),
            'POST dns_records/batch' => $this->batch($zone, $data),
            'GET dnssec' => self::ok($this->zones[$zone]['dnssec']),
            'PATCH dnssec' => $this->dnssec($zone, $data['status']),
        };
    }

    public function create(array $data): Response
    {
        if (in_array($data['name'], array_column($this->zones, 'name'), true)) {
            return self::error(400, 1061, $data['name'] . ' already exists');
        }
        if (str_ends_with($data['name'], '.unregistered')) {
            return self::error(400, 1049, $data['name'] . ' is not a registered domain');
        }
        // an IDN is kept as Unicode, and here only found as that
        $data['name'] = DnsManager\Name::unicode($data['name']);
        $id = $this->id();
        $this->records[$id] = [];
        $this->zones[$id] = $data + ['id' => $id, 'status' => 'pending', 'name_servers' => ['bob.ns.cloudflare.com', 'lola.ns.cloudflare.com'], 'vanity_name_servers' => [], 'dnssec' => ['status' => 'disabled']];

        return self::ok($this->zones[$id]);
    }

    private function delete(string $zone): Response
    {
        unset($this->zones[$zone], $this->records[$zone]);

        return self::ok(['id' => $zone]);
    }

    /** All or nothing, in the order deletes, patches, posts. */
    private function batch(string $zone, array $batch): Response
    {
        $this->batches[] = $batch;
        if (array_sum(array_map('count', $batch)) > 200) {
            return self::error(400, 81400, 'Too many changes');
        }
        $records = $this->records[$zone];
        foreach ($batch['deletes'] ?? [] as $row) {
            if (!isset($records[$row['id']])) {
                return self::error(404, 81044, 'Record does not exist.');
            }
            unset($records[$row['id']]);
        }
        foreach ($batch['patches'] ?? [] as $row) {
            $records[$row['id']] = $row + $records[$row['id']];
        }
        foreach ($batch['posts'] ?? [] as $row) {
            $id = $this->id();
            $records[$id] = ['id' => $id] + $row + ['proxied' => false];
        }
        $seen = [];
        foreach ($records as &$row) {
            if (!in_array($row['type'], ['A', 'AAAA', 'CAA', 'CNAME', 'HTTPS', 'MX', 'NS', 'PTR', 'SRV', 'SSHFP', 'SVCB', 'TLSA', 'TXT', 'LOC'], true)) {
                return self::error(400, 9000, 'Invalid DNS record type');
            }
            if ($row['ttl'] !== 1 && ($row['ttl'] < 60 || $row['ttl'] > 86400)) {
                return self::error(400, 9021, 'Invalid TTL. Must be between 60 and 86400 seconds, or 1 for Automatic.');
            }
            if (str_contains($row['content'] ?? '', '192.0.2.66')) {
                return self::error(400, 9005, 'Content for A record is invalid.');
            }
            // "content" is made of "data"; the text is what people see, and not the zone file form
            $row['content'] = isset($row['data']) ? implode(' ', array_slice($row['data'], 1)) : $row['content'];
            $key = json_encode([$row['name'], $row['type'], $row['content'], $row['data'] ?? null, $row['priority'] ?? null]);
            $address = in_array($row['type'], ['A', 'AAAA', 'CNAME'], true) ? $row['type'] : '';
            if (isset($seen['is'][$key]) || ($address === 'CNAME' && isset($seen[$row['name']])) || ($address && ($seen[$row['name']] ?? '') === 'CNAME')) {
                return self::error(400, 81053, 'An A, AAAA, or CNAME record with that host already exists.');
            }
            $seen['is'][$key] = true;
            if ($address) {
                $seen[$row['name']] = $address;
            }
        }
        $this->records[$zone] = $records;

        return self::ok([]);
    }

    private function dnssec(string $zone, string $status): Response
    {
        $this->zones[$zone]['dnssec'] = $status === 'disabled' ? ['status' => 'disabled'] : [
            'status' => 'pending', 'flags' => 257, 'algorithm' => '13', 'key_type' => 'ECDSAP256SHA256', 'digest_type' => '2', 'key_tag' => 42,
            'digest' => strtoupper(hash('sha256', $zone)), 'public_key' => base64_encode($zone),
        ];

        return self::ok($this->zones[$zone]['dnssec']);
    }

    private function id(): string
    {
        return md5('id' . ++$this->ids);
    }

    private static function page(array $rows, array $query): Response
    {
        $size = min(5000, (int) $query['per_page']);
        $rows = array_chunk(array_values($rows), $size);

        $page = (int) ($query['page'] ?? 1);

        return self::ok($rows[$page - 1] ?? [], ['page' => $page, 'total_pages' => count($rows)]);
    }

    private static function ok(array $result, array $info = []): Response
    {
        return new Response(200, json_encode(['success' => true, 'errors' => [], 'messages' => [], 'result' => $result] + ($info ? ['result_info' => $info] : [])));
    }

    private static function error(int $status, int $code, string $message): Response
    {
        return new Response($status, json_encode(['success' => false, 'errors' => [['code' => $code, 'message' => $message]], 'result' => null]));
    }
}

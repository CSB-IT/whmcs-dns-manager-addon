<?php

namespace DnsManager\Backend;

use DnsManager\Exception\BackendRejected;
use DnsManager\Exception\BackendUnavailable;
use DnsManager\Exception\DnsException;
use DnsManager\Exception\ZoneExists;
use DnsManager\Exception\ZoneIncomplete;
use DnsManager\Exception\ZoneNotFound;
use DnsManager\Http\AwsSignature;
use DnsManager\Http\CurlTransport;
use DnsManager\Http\Transport;
use DnsManager\Name;
use DnsManager\Rdata;
use DnsManager\Record;
use DnsManager\RecordSet;

/**
 * Amazon Route 53, public hosted zones only. Record sets that only Route 53 has (aliases to AWS
 * resources, routing policies) are listed with the type "AWS", and can only be changed there.
 */
final class Route53 implements Backend
{
    private const TYPES = ['A', 'AAAA', 'CAA', 'CNAME', 'HTTPS', 'MX', 'NS', 'PTR', 'SPF', 'SRV', 'SSHFP', 'SVCB', 'TLSA', 'TXT'];

    /** The type of the record sets that are not plain records. */
    private const SPECIAL = 'AWS';

    private const XMLNS = 'https://route53.amazonaws.com/doc/2013-04-01/';

    /** Limits of one change request; what an UPSERT writes counts twice. */
    private const MAX_RECORDS = 1000;
    private const MAX_CHARACTERS = 32000;

    /** Errors of requests that were not carried out, and may be sent again. */
    private const BUSY = ['Throttling', 'ThrottlingException', 'PriorRequestNotComplete'];
    private const TRIES = 3;

    private readonly string $base;
    private readonly string $delegationSet;
    private readonly AwsSignature $signature;

    /** @param array{access_key_id: string, secret_access_key: string, delegation_set_id?: string, endpoint?: string} $config */
    public function __construct(
        array $config,
        private readonly Transport $http = new CurlTransport(),
        private readonly int $retryDelay = 1,
    ) {
        // the AWS console and API write it as /delegationset/N...
        $this->delegationSet = basename(trim($config['delegation_set_id'] ?? ''));
        $this->base = ($config['endpoint'] ?? 'https://route53.amazonaws.com') . '/2013-04-01/';
        // Route 53 is a global service, which signs as us-east-1
        $this->signature = new AwsSignature($config['access_key_id'], $config['secret_access_key'], 'us-east-1', 'route53');
    }

    public static function label(): string
    {
        return 'Amazon Route 53';
    }

    public static function fields(): array
    {
        return [
            'access_key_id' => ['label' => 'Access key ID', 'help' => 'of an IAM user with the rights listed in the README', 'default' => '', 'secret' => false],
            'secret_access_key' => ['label' => 'Secret access key', 'help' => '', 'default' => '', 'secret' => true],
            'delegation_set_id' => [
                'label' => 'Reusable delegation set',
                'help' => 'ID, e.g. N1PA6795SAMPLE: all new zones get its nameservers. Empty: each zone gets different ones.',
                'default' => '', 'secret' => false, 'optional' => true,
            ],
        ];
    }

    public function capabilities(): Capabilities
    {
        return new Capabilities(self::TYPES, dnssec: false, assignsNameservers: true, immediate: false, disabledRecords: false, otherTypes: ['DS', 'NAPTR']);
    }

    public function findZone(string $name): ?RemoteZone
    {
        // sorted by name, from this one on
        $list = $this->request('GET', 'hostedzonesbyname', ['dnsname' => $name . '.', 'maxitems' => '100']);
        $found = array_values(array_filter(self::publicZones($list), static fn (RemoteZone $zone): bool => $zone->name === $name));
        if (count($found) > 1) {
            throw new BackendRejected("Route 53 has more than one public hosted zone $name: " . implode(', ', array_column($found, 'id')) . '. Delete those that are not used.');
        }

        return $found[0] ?? null;
    }

    public function zones(): array
    {
        $zones = [];
        $query = ['maxitems' => '100'];
        do {
            $list = $this->request('GET', 'hostedzone', $query);
            array_push($zones, ...self::publicZones($list));
            $query['marker'] = (string) $list->NextMarker;
        } while ((string) $list->IsTruncated === 'true');

        return $zones;
    }

    public function createZone(string $name, array $sets): RemoteZone
    {
        // Route 53 would make a second zone of the same name
        if ($this->findZone($name) !== null) {
            throw new ZoneExists("Route 53 already has the zone $name");
        }
        $answer = $this->request('POST', 'hostedzone', body: self::document('CreateHostedZoneRequest', self::element('Name', $name . '.')
            . self::element('CallerReference', bin2hex(random_bytes(16)))
            . ($this->delegationSet === '' ? '' : self::element('DelegationSetId', $this->delegationSet))));
        $zone = new RemoteZone($name, self::id($answer->HostedZone->Id));
        try {
            $this->change($zone, array_map(self::upsert(...), array_values($sets)));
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
            // a signed zone, or one with a problem with its signing, cannot be deleted
            $signing = (string) $this->request('GET', "hostedzone/{$zone->id}/dnssec", zone: $zone)->Status->ServeSignature;
            if ($signing !== 'NOT_SIGNING') {
                throw new BackendRejected("DNSSEC signing has to be switched off in Route 53 before the zone {$zone->name} can be deleted (it is $signing)");
            }
            $deletions = [];
            foreach ($this->sets($zone) as $set) {
                if (!$this->capabilities()->fixed(self::name($set->Name), (string) $set->Type, $zone->name)) {
                    $deletions[] = self::deletion($set);
                }
            }
            try {
                // only an empty zone can be deleted
                $this->change($zone, $deletions);
                $this->request('DELETE', 'hostedzone/' . $zone->id, zone: $zone);
            } catch (BackendRejected | BackendUnavailable $e) {
                $this->putBack($zone, $deletions);
                throw $e;
            }
        } catch (ZoneNotFound) {
            // gone already
        }
    }

    /**
     * After a deletion that failed: a zone that stays must not stay empty.
     *
     * @param list<array{xml: string, records: int, characters: int}> $deletions
     */
    private function putBack(RemoteZone $zone, array $deletions): void
    {
        try {
            $present = array_flip(array_map(static fn (\SimpleXMLElement $set): string => self::deletion($set)['xml'], $this->sets($zone)));
            $missing = array_values(array_filter($deletions, static fn (array $deletion): bool => !isset($present[$deletion['xml']])));
            $this->change($zone, array_map(
                static fn (array $deletion): array => ['xml' => str_replace('<Action>DELETE</Action>', '<Action>CREATE</Action>', $deletion['xml'])] + $deletion,
                $missing
            ));
        } catch (BackendRejected | BackendUnavailable) {
            // the reason why the deletion failed says more; the records are in the copy of the zone
        }
    }

    public function recordSets(RemoteZone $zone): array
    {
        $records = [];
        foreach ($this->sets($zone) as $set) {
            [$name, $type, $ttl] = [self::name($set->Name), (string) $set->Type, (int) $set->TTL];
            if (self::isSpecial($set)) {
                $records[] = Record::stored($name, self::SPECIAL, self::describe($set), $ttl);
                continue;
            }
            foreach ($set->ResourceRecords->ResourceRecord as $record) {
                $records[] = Record::stored($name, $type, self::escapes((string) $record->Value, '[0-7]{3}', octdec(...), '%03d'), $ttl);
            }
        }

        return array_values(RecordSet::group($records));
    }

    public function apply(RemoteZone $zone, array $sets): void
    {
        $present = [];
        foreach ($this->sets($zone) as $set) {
            $present[RecordSet::key(self::name($set->Name), (string) $set->Type)][] = $set;
        }
        $deletions = $writes = [];
        foreach ($sets as $set) {
            $old = $present[RecordSet::key($set->name, $set->type)] ?? [];
            foreach ($old as $one) {
                if (self::isSpecial($one)) {
                    throw new BackendRejected("{$set->name} {$set->type} is an alias or has a routing policy in Route 53, and can only be changed there");
                }
            }
            if ($set->records) {
                $writes[] = self::upsert($set);
            } elseif ($old) {
                $deletions[] = self::deletion($old[0]);
            }
        }
        // deletions first: a CNAME may take the place of the records deleted in the same request
        $this->change($zone, [...$deletions, ...$writes]);
    }

    public function adoptZone(RemoteZone $zone): void
    {
        // Route 53 treats all zones the same
    }

    public function check(): void
    {
        $this->request('GET', 'hostedzone', ['maxitems' => '1']);
        if ($this->delegationSet !== '') {
            $this->request('GET', 'delegationset/' . rawurlencode($this->delegationSet));
        }
    }

    /** @return list<\SimpleXMLElement> the ResourceRecordSet elements of the zone */
    private function sets(RemoteZone $zone): array
    {
        $sets = [];
        $query = [];
        do {
            $list = $this->request('GET', "hostedzone/{$zone->id}/rrset", $query, zone: $zone);
            foreach ($list->ResourceRecordSets->ResourceRecordSet as $set) {
                $sets[] = $set;
            }
            $query = array_filter([
                'name' => (string) $list->NextRecordName,
                'type' => (string) $list->NextRecordType,
                'identifier' => (string) $list->NextRecordIdentifier,
            ], 'strlen');
        } while ((string) $list->IsTruncated === 'true');

        return $sets;
    }

    /**
     * Sends the changes as one transaction if they fit into one request.
     *
     * @param list<array{xml: string, records: int, characters: int}> $changes
     */
    private function change(RemoteZone $zone, array $changes): void
    {
        $batches = [];
        $records = $characters = 0;
        foreach ($changes as $change) {
            $records += $change['records'];
            $characters += $change['characters'];
            if (!$batches || $records > self::MAX_RECORDS || $characters > self::MAX_CHARACTERS) {
                $batches[] = '';
                [$records, $characters] = [$change['records'], $change['characters']];
            }
            $batches[array_key_last($batches)] .= $change['xml'];
        }
        foreach ($batches as $i => $batch) {
            try {
                $this->request('POST', "hostedzone/{$zone->id}/rrset", body: self::document('ChangeResourceRecordSetsRequest', "<ChangeBatch><Changes>$batch</Changes></ChangeBatch>"), zone: $zone);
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

    /** @return array{xml: string, records: int, characters: int} */
    private static function upsert(RecordSet $set): array
    {
        $values = array_map(static fn (Record $record): string => self::escapes($record->presentation(quotedParameters: true), '\d{3}', intval(...), '%03o'), $set->records);
        $xml = self::element('Name', $set->name . '.') . self::element('Type', $set->type) . self::element('TTL', (string) $set->ttl)
            . '<ResourceRecords>' . implode('', array_map(static fn (string $value): string => '<ResourceRecord>' . self::element('Value', $value) . '</ResourceRecord>', $values)) . '</ResourceRecords>';

        return [
            'xml' => "<Change><Action>UPSERT</Action><ResourceRecordSet>$xml</ResourceRecordSet></Change>",
            'records' => 2 * count($values),
            'characters' => 2 * strlen(implode('', $values)),
        ];
    }

    /**
     * A deletion has to repeat the set exactly as it is.
     *
     * @return array{xml: string, records: int, characters: int}
     */
    private static function deletion(\SimpleXMLElement $set): array
    {
        $characters = 0;
        foreach ($set->ResourceRecords->ResourceRecord ?? [] as $record) {
            $characters += strlen((string) $record->Value);
        }

        return [
            'xml' => '<Change><Action>DELETE</Action>' . $set->asXML() . '</Change>',
            'records' => max(1, count($set->ResourceRecords->ResourceRecord ?? [])),
            'characters' => $characters,
        ];
    }

    private static function isSpecial(\SimpleXMLElement $set): bool
    {
        return isset($set->AliasTarget) || isset($set->SetIdentifier) || isset($set->TrafficPolicyInstanceId) || !isset($set->ResourceRecords);
    }

    /** What an alias or a set with a routing policy says, for people. */
    private static function describe(\SimpleXMLElement $set): string
    {
        $values = [];
        foreach ($set->ResourceRecords->ResourceRecord ?? [] as $record) {
            $values[] = (string) $record->Value;
        }
        $identifier = (string) $set->SetIdentifier;

        return $set->Type . ($identifier === '' ? '' : " [$identifier]") . ' '
            . (isset($set->AliasTarget) ? 'alias of ' . self::name($set->AliasTarget->DNSName) : implode(', ', $values));
    }

    /** @return list<RemoteZone> */
    private static function publicZones(\SimpleXMLElement $list): array
    {
        $zones = [];
        foreach ($list->HostedZones->HostedZone as $zone) {
            if ((string) $zone->Config->PrivateZone !== 'true') {
                $zones[] = new RemoteZone(self::name($zone->Name), self::id($zone->Id));
            }
        }

        return $zones;
    }

    private static function id(\SimpleXMLElement $id): string
    {
        return basename((string) $id);
    }

    /** Route 53 writes "*" and other rare characters in a name as octal escapes. */
    private static function name(\SimpleXMLElement $name): string
    {
        return Name::canonical(preg_replace_callback('/\\\\([0-7]{3})/', static fn (array $m): string => chr(octdec($m[1]) & 255), (string) $name));
    }

    /** Rewrites the numbers of the escapes in a value: they are octal in Route 53, and decimal in zone files. */
    private static function escapes(string $value, string $digits, callable $read, string $format): string
    {
        return preg_replace_callback(
            "/\\\\(?:($digits)|.)/s",
            static fn (array $m): string => isset($m[1]) ? '\\' . sprintf($format, $read($m[1])) : $m[0],
            $value
        );
    }

    private static function element(string $name, string $text): string
    {
        return "<$name>" . htmlspecialchars($text, ENT_XML1 | ENT_NOQUOTES, 'UTF-8') . "</$name>";
    }

    private static function document(string $root, string $xml): string
    {
        return "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<$root xmlns=\"" . self::XMLNS . "\">$xml</$root>";
    }

    private static function parse(string $xml): \SimpleXMLElement|false
    {
        $before = libxml_use_internal_errors(true);
        $parsed = simplexml_load_string($xml, options: LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($before);

        return $parsed;
    }

    /** @param array<string, string> $query */
    private function request(string $method, string $path, array $query = [], string $body = '', ?RemoteZone $zone = null): \SimpleXMLElement
    {
        $url = $this->base . $path . ($query ? '?' . AwsSignature::query($query) : '');
        $headers = $body === '' ? [] : ['Content-Type' => 'text/xml'];
        for ($try = 1; ; $try++) {
            $response = $this->http->send($method, $url, $this->signature->sign($method, $url, $headers, $body), $body === '' ? null : $body);
            $xml = self::parse($response->body);
            if ($response->status >= 200 && $response->status < 300 && $xml !== false) {
                return $xml;
            }
            $code = $xml ? ((string) $xml->Error->Code ?: $xml->getName()) : '';
            if (!in_array($code, self::BUSY, true) || $try === self::TRIES) {
                break;
            }
            sleep($this->retryDelay * $try);
        }
        throw self::failure($response->status, $code, $xml ?: null, $zone);
    }

    private static function failure(int $status, string $code, ?\SimpleXMLElement $xml, ?RemoteZone $zone): DnsException
    {
        if ($code === 'NoSuchHostedZone' && $zone !== null) {
            return new ZoneNotFound("Route 53 has no zone {$zone->name}");
        }
        $text = (string) $xml?->Error->Message;
        if ($text === '' && $xml !== null) {
            $text = implode(' ', array_map(strval(...), $xml->xpath('//*[local-name()="Message"]') ?: []));
        }
        $message = trim("Route 53 answered $status: $code $text", ': ');

        return in_array($status, [400, 404, 409], true) && !in_array($code, self::BUSY, true)
            ? new BackendRejected($message) : new BackendUnavailable($message);
    }
}

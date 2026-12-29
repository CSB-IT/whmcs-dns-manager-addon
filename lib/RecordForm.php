<?php

namespace DnsManager;

use DnsManager\Backend\Capabilities;
use DnsManager\Exception\ValidationException;

/** Records as people see and enter them in the editors of the client and the admin area. */
final class RecordForm
{
    /** The types offered for new records. */
    public const TYPES = ['A', 'AAAA', 'ALIAS', 'CAA', 'CNAME', 'HTTPS', 'MX', 'NS', 'SRV', 'SSHFP', 'TLSA', 'TXT'];

    /** The TTLs offered, in seconds. */
    public const TTLS = [60, 300, 600, 900, 1800, 3600, 7200, 14400, 43200, 86400, 604800];

    /** Types with the priority in a field of its own. */
    public const WITH_PRIORITY = ['MX', 'SRV'];

    private const HOST_TYPES = ['ALIAS', 'CNAME', 'MX', 'NS', 'PTR', 'SRV'];

    /**
     * @param array{name: string, type: string, priority: string, content: string, ttl: string} $input
     * @throws ValidationException
     */
    public static function read(string $zone, array $input): Record
    {
        $type = strtoupper(trim($input['type']));
        $content = trim($input['content']);
        if (in_array($type, self::HOST_TYPES, true)) {
            $content = preg_replace('/(^|\s)@$/', '${1}' . $zone, $content);
        }
        if (in_array($type, self::WITH_PRIORITY, true) && $content !== '') {
            $priority = trim($input['priority']);
            if (!ctype_digit($priority) || (int) $priority > 65535) {
                throw new ValidationException('INVALID_NUMBER', 'The priority must be a number from 0 to 65535', 'priority');
            }
            $content = (int) $priority . ' ' . $content;
        }
        if (!ctype_digit(trim($input['ttl']))) {
            throw new ValidationException('INVALID_TTL', 'The TTL must be a number', 'ttl');
        }

        return Record::of(self::name($input['name'], $zone), $type, $content, (int) $input['ttl']);
    }

    /** "www", "www.example.com" and "www.example.com." are the same in example.com; "@" or nothing is the zone. */
    public static function name(string $input, string $zone): string
    {
        $input = trim($input);
        if ($input === '' || $input === '@') {
            return $zone;
        }
        $name = Name::record($input);

        return str_ends_with($input, '.') || Name::isWithin($name, $zone) ? $name : Name::record($name . '.' . $zone);
    }

    /**
     * The fields of read(), and what a list of records needs.
     *
     * @return array{id: string, name: string, fqdn: string, type: string, priority: string, content: string, ttl: string, editable: bool, disabled: bool}
     */
    public static function fields(Record $record, string $zone): array
    {
        $content = $record->content;
        $priority = '';
        if (in_array($record->type, self::WITH_PRIORITY, true)) {
            [$priority, $content] = explode(' ', $content, 2) + ['', ''];
        }
        // text that would not survive an input field, or read() as it is: in zone file form
        if (($record->type === 'TXT' || $record->type === 'SPF')
            && (!mb_check_encoding($content, 'UTF-8') || preg_match('/[\x00-\x1f\x7f]/', $content) || Rdata::unquote(trim($content)) !== $content)) {
            $content = $record->presentation();
        }

        return [
            'id' => $record->id(),
            'name' => match (true) {
                $record->name === $zone => '@',
                Name::isWithin($record->name, $zone) => Name::unicode(substr($record->name, 0, -strlen($zone) - 1)),
                default => Name::unicode($record->name . '.'),
            },
            'fqdn' => $record->name,
            'type' => $record->type,
            'priority' => $priority,
            'content' => mb_scrub($content, 'UTF-8'),
            'ttl' => (string) $record->ttl,
            'editable' => in_array($record->type, Rdata::TYPES, true),
            'disabled' => $record->disabled,
        ];
    }

    /**
     * The TTLs to choose from.
     *
     * @param int[] $current what is set now, and has to be among them
     * @return array<int, string> the labels by seconds
     */
    public static function ttls(array $current, int $max, Lang $lang): array
    {
        $ttls = array_unique([
            ...array_filter(self::TTLS, static fn (int $ttl): bool => $ttl <= $max),
            ...array_filter($current, static fn (int $ttl): bool => $ttl > 0),
        ]);
        sort($ttls);

        return array_combine($ttls, array_map($lang->ttl(...), $ttls));
    }

    /**
     * The types to choose from.
     *
     * @param string[] $offered
     * @param string[] $current what is set now, and has to be among them
     * @return list<string>
     */
    public static function types(array $offered, array $current): array
    {
        return array_values(array_unique(array_filter([...array_intersect(self::TYPES, $offered), ...$current])));
    }

    /** @return array{name: string, type: string, priority: string, content: string, ttl: string} an empty form */
    public static function blank(int $ttl): array
    {
        return ['name' => '', 'type' => 'A', 'priority' => '10', 'content' => '', 'ttl' => (string) $ttl];
    }

    /** @return array{name: string, type: string, priority: string, content: string, ttl: string} what was posted */
    public static function posted(): array
    {
        return array_map(Input::post(...), ['name' => 'name', 'type' => 'type', 'priority' => 'priority', 'content' => 'content', 'ttl' => 'ttl']);
    }

    /**
     * For an editor: the zone's own records first, then by name and type.
     *
     * @param Record[] $records
     * @return list<array> fields() of each, without the SOA
     */
    public static function rows(array $records, string $zone, Capabilities $backend): array
    {
        $records = array_filter($records, static fn (Record $record): bool => $record->type !== 'SOA');
        $key = static fn (Record $r): array => [$r->name !== $zone, implode('.', array_reverse(explode('.', $r->name))), $r->type !== 'NS', $r->type, $r->content];
        usort($records, static fn (Record $a, Record $b): int => $key($a) <=> $key($b));

        return array_map(static function (Record $record) use ($zone, $backend): array {
            $fields = self::fields($record, $zone);

            return ['editable' => $fields['editable'] && !$backend->fixed($record->name, $record->type, $zone)] + $fields;
        }, $records);
    }
}

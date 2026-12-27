<?php

namespace DnsManager;

use DnsManager\Exception\ValidationException;

/** Reads one zone file, see ZoneFile::read(). */
final class ZoneReader
{
    /** Types that zone files of other software may have, above all those DNSSEC signing makes. */
    private const OTHER_TYPES = [
        'AFSDB', 'APL', 'CDNSKEY', 'CDS', 'CERT', 'CSYNC', 'DHCID', 'DNAME', 'DNSKEY', 'DS', 'HINFO', 'KX', 'LOC', 'LUA', 'NAPTR',
        'NSEC', 'NSEC3', 'NSEC3PARAM', 'OPENPGPKEY', 'RP', 'RRSIG', 'SMIMEA', 'URI', 'ZONEMD',
    ];

    private const WITH_TARGET = ['ALIAS', 'CNAME', 'MX', 'NS', 'PTR', 'SRV'];

    private const UNITS = ['' => 1, 's' => 1, 'm' => 60, 'h' => 3600, 'd' => 86400, 'w' => 604800];

    /** @var list<string> the lines with a known type that the module cannot write */
    public array $skipped = [];

    private string $origin;

    /** The name of the last record, for lines that start with space. */
    private string $name;

    /** @var array<string, array<string, Record>> what was read, by name and id */
    private array $records = [];

    public function __construct(private readonly string $zone, private int $ttl, private readonly bool $relativeTargets)
    {
        $this->origin = $this->name = $zone;
    }

    /**
     * @return list<Record>
     * @throws ValidationException
     */
    public function read(string $text): array
    {
        $records = [];
        foreach (self::entries($text) as [$number, $indented, $tokens, $disabled]) {
            try {
                if ($tokens[0][0] === '$') {
                    $this->directive($tokens[0], $tokens[1] ?? '');
                    continue;
                }
                if (!$indented) {
                    $this->name = $this->absolute(array_shift($tokens));
                }
                $record = $this->record($number, $tokens);
                if ($record !== null && !isset($this->records[$record->name][$record->id()])) {
                    RecordRules::inZone($this->zone, $record);
                    RecordRules::alone($record, $this->records[$record->name] ?? []);
                    $this->records[$record->name][$record->id()] = $records[] = $record->withDisabled($disabled);
                }
            } catch (ValidationException $e) {
                throw new ValidationException($e->reason, "Line $number: " . $e->getMessage(), $e->field, $number);
            }
        }

        return $records;
    }

    private function directive(string $directive, string $value): void
    {
        if ($directive === '$ORIGIN') {
            $this->origin = $this->absolute($value);
        } elseif ($directive === '$TTL') {
            $this->ttl = self::seconds($value) ?? throw new ValidationException('INVALID_TTL', 'Wrong $TTL', 'ttl');
        } else {
            throw new ValidationException('INVALID_CONTENT', "$directive is not supported");
        }
    }

    /** @param list<string> $tokens after the name: TTL and class in any order, type, content */
    private function record(int $number, array $tokens): ?Record
    {
        $ttl = $this->ttl;
        while ($tokens && (strtoupper($tokens[0]) === 'IN' || self::seconds($tokens[0]) !== null)) {
            $ttl = self::seconds(array_shift($tokens)) ?? $ttl;
        }
        $type = strtoupper((string) array_shift($tokens));
        if ($type === 'SOA') {
            return null;
        }
        if (in_array($type, self::OTHER_TYPES, true)) {
            $this->skipped[] = "Line $number: $type";

            return null;
        }
        if ($this->relativeTargets && $tokens && in_array($type, self::WITH_TARGET, true)) {
            $target = array_pop($tokens);
            $tokens[] = $target === '.' ? '.' : $this->absolute($target);
        }

        return Record::of($this->name, $type, implode(' ', $tokens), max(Record::MIN_TTL, min(Record::MAX_TTL, $ttl)));
    }

    /**
     * The entries, with comments dropped and parentheses joined.
     *
     * @return list<array{0: int, 1: bool, 2: non-empty-list<string>, 3: bool}> line number, whether it starts with space, tokens, whether disabled
     */
    private static function entries(string $text): array
    {
        $entries = [];
        $tokens = [];
        $depth = $start = 0;
        $indented = $disabled = false;
        foreach (preg_split('/\r\n|\r|\n/', $text) as $i => $line) {
            if ($depth === 0) {
                $disabled = str_starts_with($line, ZoneFile::DISABLED);
                $line = $disabled ? substr($line, strlen(ZoneFile::DISABLED)) : $line;
                [$start, $indented, $tokens] = [$i + 1, (bool) preg_match('/^\s/', $line), []];
            }
            foreach (self::tokens($line, $i + 1) as $token) {
                if ($token === '(' || $token === ')') {
                    $depth = max(0, $depth + ($token === '(' ? 1 : -1));
                } else {
                    $tokens[] = $token;
                }
            }
            if ($depth === 0 && $tokens) {
                $entries[] = [$start, $indented, $tokens, $disabled];
            }
        }
        if ($depth > 0) {
            throw new ValidationException('INVALID_CONTENT', "Line $start: a parenthesis is not closed", inputLine: $start);
        }

        return $entries;
    }

    /** @return list<string> words, quoted strings and parentheses */
    private static function tokens(string $line, int $number): array
    {
        // possessive, as backtracking runs out of stack on long texts
        $found = preg_match_all('/"[^"\\\\]*+(?:\\\\.[^"\\\\]*+)*+"|;.*+$|[()]|(?:[^\s"();\\\\]|\\\\.)++|"/', $line, $m);
        $tokens = $found ? $m[0] : [];
        if ($tokens && end($tokens)[0] === ';') {
            array_pop($tokens);
        }
        if ($found === false || in_array('"', $tokens, true)) {
            throw new ValidationException('INVALID_CONTENT', "Line $number: a quotation mark is not closed", inputLine: $number);
        }

        return $tokens;
    }

    private function absolute(string $name): string
    {
        return match (true) {
            $name === '@' => $this->origin,
            str_ends_with($name, '.') => rtrim($name, '.'),
            $this->origin === '' => $name,
            default => $name . '.' . $this->origin,
        };
    }

    private static function seconds(string $ttl): ?int
    {
        if (!preg_match('/^(?:\d+[smhdw]?)++$/i', $ttl)) {
            return null;
        }
        preg_match_all('/(\d+)([smhdw]?)/i', $ttl, $m, PREG_SET_ORDER);

        return (int) array_sum(array_map(static fn (array $part): int => (int) $part[1] * self::UNITS[strtolower($part[2])], $m));
    }
}

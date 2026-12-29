<?php

namespace DnsManager;

use DnsManager\Exception\ValidationException;

/** Reads and writes zone files (RFC 1035). */
final class ZoneFile
{
    /** Before the line of a disabled record: a comment for other software. */
    public const DISABLED = '; disabled: ';

    /** @param RecordSet[] $sets those that are not DNS become comments */
    public static function write(string $zone, array $sets): string
    {
        $order = static fn (RecordSet $set): array => [
            $set->type !== 'SOA',
            $set->type !== 'NS' || $set->name !== $zone,
            $set->name === $zone ? '' : $set->name,
            $set->type,
        ];
        usort($sets, static fn (RecordSet $a, RecordSet $b): int => $order($a) <=> $order($b));

        $lines = ['$ORIGIN ' . $zone . '.'];
        foreach ($sets as $set) {
            foreach ($set->records as $record) {
                $lines[] = match (true) {
                    in_array($record->type, Rdata::PSEUDO_TYPES, true) => "; {$record->name}. {$record->type} {$record->content}",
                    $record->disabled => self::DISABLED . $record->line(),
                    default => $record->line(),
                };
            }
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * The records of a zone file, without the SOA and repetitions. Names without a trailing dot are relative to the
     * zone or $ORIGIN, as usual; the host a record points to only if $relativeTargets.
     *
     * @param list<string>|null $skipped is given the lines with a known type that the module cannot write
     * @return list<Record>
     * @throws ValidationException with the number of the wrong line, also when the records do not go together
     */
    public static function read(string $zone, string $text, int $defaultTtl = Record::DEFAULT_TTL, bool $relativeTargets = true, ?array &$skipped = null): array
    {
        $reader = new ZoneReader($zone, $defaultTtl, $relativeTargets);
        $records = $reader->read($text);
        $skipped = $reader->skipped;

        return $records;
    }

    /** Sends the zone file to the browser and ends the request; returns only if output has begun already. */
    public static function download(string $zone, string $text): void
    {
        if (headers_sent()) {
            return;
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: text/plain; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $zone . '.zone"');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        echo $text;
        exit;
    }
}

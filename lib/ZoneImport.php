<?php

namespace DnsManager;

use DnsManager\Exception\ValidationException;

/** A zone file into an existing zone, for the editors of the client and the admin area. */
final class ZoneImport
{
    /** The sets of the file take the place of those of the same name and type; everything else stays. */
    public const MERGE = 'merge';

    /** The zone has the records of the file and nothing else. */
    public const REPLACE = 'replace';

    /** Which NS records are taken from the file: none, those of subdomains, or the zone's own as well. */
    public const NS_NONE = 0;
    public const NS_SUBDOMAINS = 1;
    public const NS_ALL = 2;

    /** Form fields */
    public const FILE = 'zonefile';
    public const TEXT = 'zonetext';

    private const MAX_BYTES = 524288;

    /**
     * The SOA, records of types the module cannot write, and the NS records that $ns leaves out stay
     * as they are in the zone. What the DNS server of the zone cannot have is skipped: record types,
     * disabled records, and nameservers of the zone if the provider picks them.
     *
     * @return array{imported: int, skipped: int}
     * @throws ValidationException with the number of the wrong line; nothing is changed then
     */
    public static function run(Zone $zone, string $text, string $mode, int $ns, int $defaultTtl, string $source): array
    {
        $skipped = [];
        $all = ZoneFile::read($zone->name, $text, $defaultTtl, skipped: $skipped);
        $backend = Dns::instance()->backends->get($zone->backendId)->capabilities();
        $records = array_values(array_filter($all, static fn (Record $record): bool => $backend->holds($record, $zone->name) && ($record->type !== 'NS'
            || $ns === self::NS_ALL || ($ns === self::NS_SUBDOMAINS && $record->name !== $zone->name))));
        if (!$records) {
            throw new ValidationException('EMPTY_IMPORT', 'There are no records to import', self::TEXT);
        }
        $target = Dns::records($zone);
        match ($mode) {
            self::MERGE => $target->merge($records, $source),
            self::REPLACE => $target->replace($records, $source, keepDelegations: $ns === self::NS_NONE),
            default => throw new ValidationException('INVALID_MODE', 'Choose how to import', 'mode'),
        };

        return ['imported' => count($records), 'skipped' => count($skipped) + count($all) - count($records)];
    }

    /** The uploaded file, or else the text that was pasted. */
    public static function posted(): string
    {
        $file = $_FILES[self::FILE] ?? null;
        $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($error === UPLOAD_ERR_INI_SIZE || ($error === UPLOAD_ERR_OK && $file['size'] > self::MAX_BYTES)) {
            throw new ValidationException('IMPORT_TOO_LARGE', 'The file is too large', self::FILE);
        }
        if ($error === UPLOAD_ERR_NO_FILE) {
            $text = Input::post(self::TEXT);
        } else {
            $text = $error === UPLOAD_ERR_OK && is_uploaded_file($file['tmp_name']) ? file_get_contents($file['tmp_name']) : false;
            if ($text === false) {
                throw new ValidationException('EMPTY_IMPORT', 'The file could not be uploaded', self::FILE);
            }
        }

        return preg_replace('/^\xEF\xBB\xBF/', '', $text);
    }

    /** Sends the zone file to the browser and ends the request; returns only if output has begun already. */
    public static function download(Zone $zone): void
    {
        $text = Dns::zones()->export($zone);
        if (headers_sent()) {
            return;
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: text/plain; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $zone->name . '.zone"');
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');
        echo $text;
        exit;
    }
}

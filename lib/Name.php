<?php

namespace DnsManager;

use DnsManager\Exception\ValidationException;

/**
 * Domain names. Inside the module every name is lowercase ASCII (punycode), fully qualified and
 * without the trailing dot; the backends add what their API needs.
 */
final class Name
{
    /** The module's form of a name a backend or a database holds. Nothing is checked. */
    public static function canonical(string $name): string
    {
        $name = strtolower(trim($name));

        return $name === '.' ? '.' : rtrim($name, '.');
    }

    /** A name for a record: underscores and a leading "*" label are allowed. */
    public static function record(string $name, string $field = 'name'): string
    {
        $ascii = self::ascii($name, $field);
        $labels = explode('.', $ascii);
        if ($labels[0] === '*' && count($labels) > 1) {
            array_shift($labels);
        }
        self::check($labels, '/^[a-z0-9_-]+$/', $ascii, $field);

        return $ascii;
    }

    /** A name for a zone: at least two labels. */
    public static function zone(string $name): string
    {
        $ascii = self::ascii($name, 'zone');
        $labels = explode('.', $ascii);
        if (count($labels) < 2) {
            throw new ValidationException('INVALID_NAME', "\"$name\" is not a domain name", 'zone');
        }
        self::check($labels, '/^[a-z0-9_]([a-z0-9_-]*[a-z0-9])?$/', $ascii, 'zone');

        return $ascii;
    }

    /** The zone name, or null if there can be no zone of this name. */
    public static function tryZone(string $name): ?string
    {
        try {
            return self::zone($name);
        } catch (ValidationException) {
            return null;
        }
    }

    /** For people, and for WHMCS's tables, which hold IDNs in UTF-8. */
    public static function unicode(string $name): string
    {
        if (!str_contains($name, 'xn--')) {
            return $name;
        }

        return idn_to_utf8($name, IDNA_NONTRANSITIONAL_TO_UNICODE, INTL_IDNA_VARIANT_UTS46) ?: $name;
    }

    /** A host name a record points to: not an IP address, and never a bare "mail". */
    public static function host(string $name): string
    {
        $ascii = self::record($name, 'content');
        if (!str_contains($ascii, '.') || str_starts_with($ascii, '*') || filter_var($ascii, FILTER_VALIDATE_IP)) {
            throw new ValidationException('INVALID_HOST', "\"$name\" is not a full host name");
        }

        return $ascii;
    }

    public static function isWithin(string $name, string $zone): bool
    {
        return $name === $zone || str_ends_with($name, '.' . $zone);
    }

    /** @return list<string> the name and its parents down to two labels, longest first */
    public static function zoneCandidates(string $name): array
    {
        $labels = explode('.', $name);
        $names = [];
        for ($i = 0; $i < count($labels) - 1; $i++) {
            $names[] = implode('.', array_slice($labels, $i));
        }

        return $names;
    }

    private static function ascii(string $name, string $field): string
    {
        $ascii = self::canonical($name);
        if (preg_match('/[^\x00-\x7f]/', $ascii)) {
            // ext-intl, or the polyfill that comes with WHMCS
            $ascii = idn_to_ascii(self::canonical(mb_strtolower($name, 'UTF-8')), IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
        }
        if (!is_string($ascii) || $ascii === '' || $ascii === '.' || strlen($ascii) > 253) {
            throw new ValidationException('INVALID_NAME', "\"$name\" is not a valid name", $field);
        }

        return $ascii;
    }

    /** @param string[] $labels */
    private static function check(array $labels, string $pattern, string $name, string $field): void
    {
        foreach ($labels as $label) {
            if (strlen($label) > 63 || !preg_match($pattern, $label)) {
                throw new ValidationException('INVALID_NAME', "\"$name\" is not a valid name", $field);
            }
        }
    }
}

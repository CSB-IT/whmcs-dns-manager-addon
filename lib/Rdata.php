<?php

namespace DnsManager;

use DnsManager\Exception\ValidationException;

/**
 * The content of records, in two forms:
 *
 *  - canonical, used everywhere in the module: as in a zone file with the priority in front, but
 *    host names have no trailing dot, and a TXT value is the plain text (no quotes, not split);
 *  - presentation, as a zone file (and the PowerDNS API) has it.
 *
 * Two records are the same exactly when their canonical contents are equal.
 */
final class Rdata
{
    /** The types the module can write. Records of other types are listed and never touched. */
    public const TYPES = ['A', 'AAAA', 'ALIAS', 'CAA', 'CNAME', 'HTTPS', 'MX', 'NS', 'PTR', 'SPF', 'SRV', 'SSHFP', 'SVCB', 'TLSA', 'TXT'];

    /** Types with one host name at the end, and the number of integers before it. */
    private const HOST_TYPES = ['ALIAS' => 0, 'CNAME' => 0, 'NS' => 0, 'PTR' => 0, 'MX' => 1, 'SRV' => 3];

    /** What a provider has in place of records: listed under this type, but not DNS. */
    public const PSEUDO_TYPES = ['AWS'];

    private const MAX_LENGTH = 4096;

    /** Checks what somebody entered and returns its canonical form. */
    public static function validate(string $type, string $content): string
    {
        if (!in_array($type, self::TYPES, true)) {
            throw new ValidationException('INVALID_TYPE', "Records of the type \"$type\" cannot be edited", 'type');
        }
        $content = trim($content);
        if ($content === '') {
            throw new ValidationException('EMPTY_CONTENT', 'The content is empty');
        }
        if (strlen($content) > self::MAX_LENGTH) {
            throw new ValidationException('CONTENT_TOO_LONG', 'The content is longer than ' . self::MAX_LENGTH . ' characters');
        }
        if ($type === 'TXT' || $type === 'SPF') {
            return self::unquote($content);
        }
        if (preg_match('/[^\x20-\x7e]/', $content) && !isset(self::HOST_TYPES[$type])) {
            throw self::invalid($type, $content);
        }

        return match ($type) {
            'A' => filter_var($content, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ?: throw new ValidationException('INVALID_IPV4', "\"$content\" is not an IPv4 address"),
            'AAAA' => filter_var($content, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)
                ? inet_ntop(inet_pton($content)) : throw new ValidationException('INVALID_IPV6', "\"$content\" is not an IPv6 address"),
            'CAA' => self::caa($content),
            'SSHFP' => self::sshfp($content),
            'TLSA' => self::tlsa($content),
            'HTTPS', 'SVCB' => self::svcb($type, $content),
            default => self::hostRecord($type, $content),
        };
    }

    /** The canonical form of what a backend holds. Never fails: odd records must stay readable. */
    public static function fromPresentation(string $type, string $content): string
    {
        $content = trim($content);
        if ($type === 'TXT' || $type === 'SPF') {
            return self::unquote($content);
        }
        if ($type === 'AAAA' && filter_var($content, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            return inet_ntop(inet_pton($content));
        }
        if (isset(self::HOST_TYPES[$type])) {
            $parts = preg_split('/\s+/', $content);
            $parts[] = Name::canonical((string) array_pop($parts));

            return implode(' ', $parts);
        }
        if ($type === 'HTTPS' || $type === 'SVCB') {
            $parts = preg_split('/\s+/', $content, 3);
            if (isset($parts[1])) {
                $parts[1] = Name::canonical($parts[1]);
            }
            if (isset($parts[2])) {
                $parts[2] = self::plainParameters($parts[2]);
            }

            return implode(' ', $parts);
        }
        if (($type === 'TLSA' || $type === 'SSHFP') && preg_match($type === 'TLSA' ? '/^(\d+\s+\d+\s+\d+)\s+(.+)$/' : '/^(\d+\s+\d+)\s+(.+)$/', $content, $m)) {
            return preg_replace('/\s+/', ' ', $m[1]) . ' ' . strtolower(preg_replace('/\s+/', '', $m[2]));
        }

        return $content;
    }

    /** The zone file form of a canonical content. */
    public static function toPresentation(string $type, string $content): string
    {
        if ($type === 'TXT' || $type === 'SPF') {
            return self::quote($content);
        }
        if (isset(self::HOST_TYPES[$type])) {
            return str_ends_with($content, '.') ? $content : $content . '.';
        }
        if ($type === 'HTTPS' || $type === 'SVCB') {
            $parts = explode(' ', $content, 3);
            if (isset($parts[1]) && !str_ends_with($parts[1], '.')) {
                $parts[1] .= '.';
            }

            return implode(' ', $parts);
        }

        return $content;
    }

    /** Text as quoted strings of at most 255 bytes, e.g. a long DKIM key. */
    public static function quote(string $text): string
    {
        $strings = array_map(
            static fn (string $part): string => '"' . preg_replace_callback(
                '/[^\x20-\x7e]|["\\\\]/',
                static fn (array $m): string => ord($m[0]) < 32 || ord($m[0]) > 126 ? sprintf('\\%03d', ord($m[0])) : '\\' . $m[0],
                $part
            ) . '"',
            $text === '' ? [''] : str_split($text, 255)
        );

        return implode(' ', $strings);
    }

    /** The text of one or more quoted strings; anything else is already plain text. */
    public static function unquote(string $content): string
    {
        // possessive, as backtracking runs out of stack on long texts
        $string = '"([^"\\\\]*+(?:\\\\.[^"\\\\]*+)*+)"';
        if (!preg_match('/^' . $string . '(?:\s*+' . $string . ')*+$/s', $content)) {
            return $content;
        }
        preg_match_all('/' . $string . '/s', $content, $m);

        return implode('', array_map(static fn (string $part): string => preg_replace_callback(
            '/\\\\(\d{3}|.)/s',
            static fn (array $e): string => strlen($e[1]) === 3 && (int) $e[1] < 256 ? chr((int) $e[1]) : $e[1],
            $part
        ), $m[1]));
    }

    /** Puts quotation marks around the values of HTTPS and SVCB parameters, as the APIs of some providers show them. */
    public static function quoteParameters(string $content): string
    {
        return preg_replace('/(?<= )([a-z0-9-]+)=(?!\d+(?: |$))([^" ]+)/i', '$1="$2"', $content);
    }

    /** One of the two ways to write the parameters of HTTPS and SVCB records: with no quotation marks that are not needed. */
    private static function plainParameters(string $parameters): string
    {
        return preg_replace('/(?<!\S)([a-z0-9-]+)="([^"\\\\\s;()]+)"(?!\S)/i', '$1=$2', $parameters);
    }

    private static function hostRecord(string $type, string $content): string
    {
        $count = self::HOST_TYPES[$type];
        $parts = preg_split('/\s+/', $content);
        if (count($parts) !== $count + 1) {
            throw self::invalid($type, $content);
        }
        $host = array_pop($parts);
        // "0 ." means "no mail here" (RFC 7505), "0 0 0 ." "no such service" (RFC 2782)
        $none = $host === '.' && ($type === 'MX' || $type === 'SRV');

        return implode(' ', [...array_map(static fn (string $n): int => self::integer($type, $n, 65535), $parts), $none ? '.' : Name::host($host)]);
    }

    private static function caa(string $content): string
    {
        if (!preg_match('/^(\d+)\s+([a-z0-9]+)\s+(.+)$/i', $content, $m)) {
            throw self::invalid('CAA', $content);
        }
        $value = self::unquote($m[3]);
        if (strlen($value) > 255) {
            throw self::invalid('CAA', $content);
        }

        return self::integer('CAA', $m[1], 255) . ' ' . strtolower($m[2]) . ' ' . self::quote($value);
    }

    private static function sshfp(string $content): string
    {
        if (!preg_match('/^([1-4]|6)\s+([12])\s+([0-9a-f\s]+)$/i', $content, $m)) {
            throw self::invalid('SSHFP', $content);
        }

        return $m[1] . ' ' . $m[2] . ' ' . self::hex('SSHFP', $m[3], [1 => 40, 2 => 64][(int) $m[2]]);
    }

    private static function tlsa(string $content): string
    {
        if (!preg_match('/^([0-3])\s+([01])\s+([0-2])\s+([0-9a-f\s]+)$/i', $content, $m)) {
            throw self::invalid('TLSA', $content);
        }

        return "$m[1] $m[2] $m[3] " . self::hex('TLSA', $m[4], [0 => null, 1 => 64, 2 => 128][(int) $m[3]]);
    }

    /** The parameters are left to the backend to check. */
    private static function svcb(string $type, string $content): string
    {
        $parts = preg_split('/\s+/', $content, 3);
        if (count($parts) < 2) {
            throw self::invalid($type, $content);
        }
        $parts[0] = self::integer($type, $parts[0], 65535);
        $parts[1] = $parts[1] === '.' ? '.' : Name::host($parts[1]);
        if (isset($parts[2])) {
            $parts[2] = self::plainParameters($parts[2]);
        }

        return implode(' ', $parts);
    }

    private static function hex(string $type, string $hex, ?int $length): string
    {
        $hex = strtolower(preg_replace('/\s+/', '', $hex));
        if (strlen($hex) % 2 || ($length !== null && strlen($hex) !== $length)) {
            throw new ValidationException('INVALID_HASH', "The $type hash has a wrong length");
        }

        return $hex;
    }

    private static function integer(string $type, string $value, int $max): int
    {
        if (!preg_match('/^\d{1,5}$/', $value) || (int) $value > $max) {
            throw new ValidationException('INVALID_NUMBER', "\"$value\" in the $type record is not a number between 0 and $max");
        }

        return (int) $value;
    }

    private static function invalid(string $type, string $content): ValidationException
    {
        return new ValidationException('INVALID_CONTENT', "\"$content\" is not a valid $type record");
    }
}

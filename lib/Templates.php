<?php

namespace DnsManager;

use DnsManager\Exception\ValidationException;
use WHMCS\Database\Capsule;

/**
 * The records new zones start with: the default template (product 0), and one for each product that
 * gets a zone when it is ordered. A template is text in zone file form, where {domain} is the zone
 * and {ip} the address of the service. Lines with an {ip} that is not known are left out.
 */
class Templates
{
    public const DEFAULT = 0;

    /** @return array<int, string> by product id */
    public function all(): array
    {
        return Capsule::table(Schema::TEMPLATES)->orderBy('product_id')->pluck('records', 'product_id')->all();
    }

    /** Whether ordering the product creates a zone. */
    public function has(int $productId): bool
    {
        return $productId !== self::DEFAULT && Capsule::table(Schema::TEMPLATES)->where('product_id', $productId)->exists();
    }

    /** @throws ValidationException when the template does not make sense */
    public function save(int $productId, string $text): void
    {
        self::parse($text, 'example.com', '192.0.2.1');
        $this->delete($productId);
        Capsule::table(Schema::TEMPLATES)->insert(['product_id' => $productId, 'records' => $text]);
    }

    public function delete(int $productId): void
    {
        Capsule::table(Schema::TEMPLATES)->where('product_id', $productId)->delete();
    }

    /**
     * The records of the product's template, or of the default one.
     *
     * @return list<Record>
     */
    public function records(int $productId, string $zone, ?string $ip = null): array
    {
        $text = Capsule::table(Schema::TEMPLATES)->where('product_id', $productId)->value('records')
            ?? Capsule::table(Schema::TEMPLATES)->where('product_id', self::DEFAULT)->value('records');

        return self::parse((string) $text, $zone, $ip);
    }

    /** @return list<Record> */
    private static function parse(string $text, string $zone, ?string $ip): array
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $text = preg_replace('/^.*\{ip\}.*$/m', '', $text);
        }

        // a name needs the final dot, or it would be taken as relative to the zone
        $text = preg_replace('/^(\S*\{domain\})(?=\s)/m', '$1.', $text);

        // targets are taken as they are: people write "mail.example.net" without the dot
        $records = ZoneFile::read($zone, strtr($text, ['{domain}' => $zone, '{ip}' => (string) $ip]), relativeTargets: false, skipped: $skipped);
        if ($skipped) {
            throw new ValidationException('INVALID_TYPE', $skipped[0] . ' records are not supported', 'type');
        }

        return $records;
    }
}

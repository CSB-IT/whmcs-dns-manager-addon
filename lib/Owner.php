<?php

namespace DnsManager;

/**
 * What a zone belongs to: a domain or a service of WHMCS (and through it, to whoever has that now),
 * a client directly, or nobody.
 */
final class Owner
{
    public const DOMAIN = 'domain';
    public const SERVICE = 'service';
    public const CLIENT = 'client';
    public const NONE = 'none';
    public const TYPES = [self::DOMAIN, self::SERVICE, self::CLIENT, self::NONE];

    private function __construct(public readonly string $type, public readonly int $id)
    {
    }

    /** @param int $id tbldomains.id */
    public static function domain(int $id): self
    {
        return new self(self::DOMAIN, $id);
    }

    /** @param int $id tblhosting.id */
    public static function service(int $id): self
    {
        return new self(self::SERVICE, $id);
    }

    public static function client(int $id): self
    {
        return new self(self::CLIENT, $id);
    }

    public static function none(): self
    {
        return new self(self::NONE, 0);
    }

    public function __toString(): string
    {
        return $this->type === self::NONE ? self::NONE : $this->type . ' #' . $this->id;
    }

    public static function fromRow(object $row): self
    {
        return in_array($row->owner_type, self::TYPES, true) ? new self($row->owner_type, (int) $row->owner_id) : self::none();
    }
}

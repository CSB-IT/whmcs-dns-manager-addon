<?php

namespace DnsManager;

use DnsManager\Exception\ValidationException;

/** One DNS record; see Rdata for the form of the content. */
final class Record
{
    public const DEFAULT_TTL = 3600;
    public const MIN_TTL = 60;
    public const MAX_TTL = 604800;

    private function __construct(
        public readonly string $name,
        public readonly string $type,
        public readonly string $content,
        public readonly int $ttl,
        public readonly bool $disabled,
    ) {
    }

    /** A record to be written; throws ValidationException. The name is fully qualified. */
    public static function of(string $name, string $type, string $content, int $ttl = self::DEFAULT_TTL): self
    {
        if ($ttl < self::MIN_TTL || $ttl > self::MAX_TTL) {
            throw new ValidationException('INVALID_TTL', 'The TTL must be between ' . self::MIN_TTL . ' and ' . self::MAX_TTL . ' seconds', 'ttl');
        }
        $type = strtoupper(trim($type));

        return new self(Name::record($name), $type, Rdata::validate($type, $content), $ttl, false);
    }

    /** A record as a backend holds it: taken as it is. */
    public static function stored(string $name, string $type, string $presentation, int $ttl, bool $disabled = false): self
    {
        $type = strtoupper($type);

        return new self(Name::canonical($name), $type, Rdata::fromPresentation($type, $presentation), $ttl, $disabled);
    }

    public static function a(string $name, string $ip, int $ttl = self::DEFAULT_TTL): self
    {
        return self::of($name, 'A', $ip, $ttl);
    }

    public static function cname(string $name, string $target, int $ttl = self::DEFAULT_TTL): self
    {
        return self::of($name, 'CNAME', $target, $ttl);
    }

    public static function mx(string $name, int $priority, string $host, int $ttl = self::DEFAULT_TTL): self
    {
        return self::of($name, 'MX', $priority . ' ' . $host, $ttl);
    }

    /** @param string $text the plain text, unquoted */
    public static function txt(string $name, string $text, int $ttl = self::DEFAULT_TTL): self
    {
        return self::of($name, 'TXT', $text, $ttl);
    }

    public function withTtl(int $ttl): self
    {
        return new self($this->name, $this->type, $this->content, $ttl, $this->disabled);
    }

    /** Disabled records are in the zone, but not answered; not every backend has them. */
    public function withDisabled(bool $disabled): self
    {
        return new self($this->name, $this->type, $this->content, $this->ttl, $disabled);
    }

    /**
     * Identifies the record in its zone by what it says, as not every backend has record ids. A
     * changed record has another id, so an edit never hits something the editor has not seen.
     */
    public function id(): string
    {
        return substr(hash('sha256', $this->name . "\0" . $this->type . "\0" . $this->content), 0, 24);
    }

    public function equals(self $other): bool
    {
        return $this->id() === $other->id();
    }

    /** @param bool $quotedParameters as 'alpn="h2"' in HTTPS and SVCB records, which means the same */
    public function presentation(bool $quotedParameters = false): string
    {
        $text = Rdata::toPresentation($this->type, $this->content);

        return $quotedParameters && ($this->type === 'HTTPS' || $this->type === 'SVCB') ? Rdata::quoteParameters($text) : $text;
    }

    /** A zone file line. */
    public function line(): string
    {
        return sprintf('%s. %d IN %s %s', $this->name, $this->ttl, $this->type, $this->presentation());
    }
}

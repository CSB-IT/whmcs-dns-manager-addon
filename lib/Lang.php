<?php

namespace DnsManager;

/**
 * The client-facing texts: lang/english.php, the visitor's language over it, then
 * lang/overrides/<language>.php (local changes that survive an update).
 */
final class Lang
{
    public const FALLBACK = 'english';

    /** @var array<string, string> */
    private readonly array $texts;

    public function __construct(string $language)
    {
        $language = preg_match('/^[a-z-]+$/', strtolower($language)) ? strtolower($language) : self::FALLBACK;
        $this->texts = array_merge(self::load(self::FALLBACK), self::load($language), self::load("overrides/$language"));
    }

    /** The language of the client area visitor. */
    public static function current(): self
    {
        try {
            $language = (string) \Lang::getName();
        } catch (\Throwable) {
            $language = (string) ($_SESSION['Language'] ?? '');
        }

        return new self($language);
    }

    /** @return array<string, string> */
    public function all(): array
    {
        return $this->texts;
    }

    public function has(string $key): bool
    {
        return isset($this->texts[$key]);
    }

    /** @param array<string, string> $values for the {placeholders} */
    public function get(string $key, array $values = []): string
    {
        $replace = [];
        foreach ($values as $name => $value) {
            $replace['{' . $name . '}'] = $value;
        }

        return strtr($this->texts[$key] ?? $key, $replace);
    }

    public function ttl(int $seconds): string
    {
        return $this->has("ttl_$seconds") ? $this->get("ttl_$seconds") : $this->get('ttl_seconds', ['n' => (string) $seconds]);
    }

    /** @return array<string, string> */
    private static function load(string $language): array
    {
        $_ADDONLANG = [];
        $file = dirname(__DIR__) . "/lang/$language.php";
        if (is_file($file)) {
            include $file;
        }

        return $_ADDONLANG;
    }
}

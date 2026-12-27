<?php

namespace DnsManager;

/** Request input as the person typed it, see Html. */
final class Input
{
    public static function post(string $field): string
    {
        return self::text($_POST[$field] ?? '');
    }

    public static function get(string $field): string
    {
        return self::text($_GET[$field] ?? '');
    }

    /** @return list<string> the strings of a posted list, e.g. ids[] */
    public static function postList(string $field): array
    {
        $values = $_POST[$field] ?? [];

        return is_array($values) ? array_values(array_map(Html::decode(...), array_filter($values, 'is_string'))) : [];
    }

    public static function isPost(): bool
    {
        return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? Html::decode($value) : '';
    }
}

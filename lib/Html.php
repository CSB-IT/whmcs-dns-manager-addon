<?php

namespace DnsManager;

/**
 * HTML output and WHMCS's input encoding: WHMCS runs every request variable through
 * htmlspecialchars before a module sees it, and stores names that way too. Such text is decoded
 * once where it comes in (Input, decode()) and escaped once where it goes out (e()).
 */
final class Html
{
    public static function e(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function decode(mixed $value): string
    {
        return html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML401, 'UTF-8');
    }
}

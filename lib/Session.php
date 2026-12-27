<?php

namespace DnsManager;

/**
 * What the pages keep in the session: a CSRF token and the message for the page after a redirect;
 * one of each for the client and the admin area.
 */
final class Session
{
    public const FIELD = 'dnsmanager_csrf';

    /** @param 'client'|'admin' $area */
    public function __construct(private readonly string $area)
    {
    }

    public function token(): string
    {
        $key = "dnsmanager_{$this->area}_csrf";
        if (empty($_SESSION[$key]) || !is_string($_SESSION[$key])) {
            $_SESSION[$key] = bin2hex(random_bytes(32));
        }

        return $_SESSION[$key];
    }

    public function check(): bool
    {
        $expected = $_SESSION["dnsmanager_{$this->area}_csrf"] ?? '';
        $sent = $_POST[self::FIELD] ?? '';

        return is_string($sent) && is_string($expected) && $expected !== '' && hash_equals($expected, $sent);
    }

    public function flash(string $message): void
    {
        $_SESSION["dnsmanager_{$this->area}_flash"] = $message;
    }

    public function takeFlash(): string
    {
        $key = "dnsmanager_{$this->area}_flash";
        $message = $_SESSION[$key] ?? '';
        unset($_SESSION[$key]);

        return is_string($message) ? $message : '';
    }

    /** After a successful POST, so that reloading the page does not repeat it. */
    public static function redirect(string $url): void
    {
        if (!headers_sent()) {
            header('Location: ' . $url, true, 303);
            exit;
        }
    }
}

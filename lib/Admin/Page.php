<?php

namespace DnsManager\Admin;

use DnsManager\Automation;
use DnsManager\Dns;
use DnsManager\Exception\DnsException;
use DnsManager\Html;
use DnsManager\Input;
use DnsManager\Session;

/** One view of the admin page, with the pieces of HTML they share. */
abstract class Page
{
    protected const SOURCE = 'admin area';
    protected const PER_PAGE = 50;

    public function __construct(
        protected readonly Dns $dns,
        protected readonly Automation $automation,
        private readonly Session $session,
        private readonly string $link,
    ) {
    }

    /** Prints the view. */
    abstract public function show(): void;

    /**
     * Does what a form of the view asks for.
     *
     * @return array{0: string, 1: array{0: string, 1?: array}} the message, and url() of where to go next
     * @throws DnsException whose message is shown
     */
    public function post(string $action): array
    {
        throw new DnsException('Unknown action');
    }

    public function url(string $view, array $params = []): string
    {
        return $this->link . '&' . http_build_query(['view' => $view] + $params);
    }

    protected function link(string $text, string $view, array $params = []): string
    {
        return '<a href="' . Html::e($this->url($view, $params)) . '">' . Html::e($text) . '</a>';
    }

    /**
     * @param array{0: string, 1?: array} $target url() of the page that handles it
     * @param array<string, string|int> $hidden with "action"
     * @param string $body HTML
     */
    protected function form(array $target, array $hidden, string $body, string $confirm = '', bool $upload = false): string
    {
        $html = '<form method="post" action="' . Html::e($this->url(...$target)) . '"' . ($upload ? ' enctype="multipart/form-data"' : '')
            . ($confirm === '' ? '' : ' onsubmit="return confirm(' . Html::e(json_encode($confirm, JSON_UNESCAPED_UNICODE)) . ')"') . '>';
        foreach ([Session::FIELD => $this->session->token()] + $hidden as $name => $value) {
            $html .= '<input type="hidden" name="' . Html::e($name) . '" value="' . Html::e($value) . '">';
        }

        // the admin area checks a token of its own
        return $html . (function_exists('generate_token') ? generate_token() : '') . $body . '</form>';
    }

    protected static function submit(string $text, string $class = 'btn-primary'): string
    {
        return '<button type="submit" class="btn ' . $class . '">' . Html::e($text) . '</button>';
    }

    protected static function input(string $name, string $value, string $attributes = ''): string
    {
        return '<input type="text" name="' . Html::e($name) . '" value="' . Html::e($value) . '" class="form-control input-inline" ' . $attributes . '>';
    }

    protected static function textarea(string $name, string $value, int $rows, string $attributes = ''): string
    {
        return '<textarea name="' . Html::e($name) . '" rows="' . $rows . '" class="form-control" style="font-family:monospace" spellcheck="false" ' . $attributes . '>'
            . Html::e($value) . '</textarea>';
    }

    /** @param array<int|string, string> $options text by value */
    protected static function select(string $name, array $options, string $selected, string $attributes = ''): string
    {
        $html = '<select name="' . Html::e($name) . '" class="form-control select-inline" ' . $attributes . '>';
        foreach ($options as $value => $text) {
            $html .= '<option value="' . Html::e($value) . '"' . ((string) $value === $selected ? ' selected' : '') . '>' . Html::e($text) . '</option>';
        }

        return $html . '</select>';
    }

    /** @param array<string, string> $rows HTML by label */
    protected static function fields(array $rows): string
    {
        $html = '<table class="form" width="100%" border="0" cellspacing="2" cellpadding="3">';
        foreach ($rows as $label => $field) {
            $html .= '<tr><td class="fieldlabel" width="20%">' . Html::e($label) . '</td><td class="fieldarea">' . $field . '</td></tr>';
        }

        return $html . '</table>';
    }

    /**
     * @param string[] $headers
     * @param array<int, string[]> $rows cells in HTML
     */
    protected static function table(array $headers, array $rows, string $none = 'None'): string
    {
        $html = '<table class="datatable" width="100%"><tr>' . implode('', array_map(static fn (string $text): string => '<th>' . Html::e($text) . '</th>', $headers)) . '</tr>';
        foreach ($rows as $cells) {
            $html .= '<tr>' . implode('', array_map(static fn (string $cell): string => '<td class="break">' . $cell . '</td>', $cells)) . '</tr>';
        }

        return $html . ($rows ? '' : '<tr><td colspan="' . count($headers) . '" align="center">' . Html::e($none) . '</td></tr>') . '</table>';
    }

    protected static function heading(string $text): string
    {
        return '<h2 style="margin-top:25px">' . Html::e($text) . '</h2>';
    }

    protected static function info(string $text): string
    {
        return '<p>' . Html::e($text) . '</p>';
    }

    protected static function number(): int
    {
        return max(1, (int) Input::get('p'));
    }

    protected function pager(int $total, string $view, array $params = []): string
    {
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $now = min(self::number(), $pages);
        $html = '<p>' . $total . ' in total, page ' . $now . ' of ' . $pages;
        $html .= $now > 1 ? ' ' . $this->link('« Previous', $view, ['p' => $now - 1] + $params) : '';

        return $html . ($now < $pages ? ' ' . $this->link('Next »', $view, ['p' => $now + 1] + $params) : '') . '</p>';
    }

    protected static function time(int|string $timestamp): string
    {
        return Html::e(date('Y-m-d H:i', (int) $timestamp));
    }
}

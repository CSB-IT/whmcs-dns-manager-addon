<?php

namespace DnsManager\Admin;

use DnsManager\Automation;
use DnsManager\Dns;
use DnsManager\Exception\DnsException;
use DnsManager\Html;
use DnsManager\Input;
use DnsManager\Session;

/**
 * Addons > DNS Manager. The admin area is English only. Each view is a Page; a successful POST
 * redirects, a failed one shows the same view again with what was entered.
 */
final class Controller
{
    private const PAGES = [
        'zones' => ['Zones', ZonesPage::class],
        'zone' => [null, ZonePage::class],
        'templates' => ['Templates', TemplatesPage::class],
        'deleted' => ['Deleted zones', DeletedPage::class],
        'log' => ['Log', LogPage::class],
        'import' => ['SoluteDNS import', ImportPage::class],
        'backends' => ['DNS servers', BackendsPage::class],
    ];

    /** @param array{modulelink: string} $vars */
    public static function output(array $vars): void
    {
        $session = new Session('admin');
        $dns = Dns::instance();
        $view = Input::get('view');
        if (!isset(self::PAGES[$view])) {
            $view = 'zones';
        }
        if ($view !== 'backends' && $dns->backends->ids() === []) {
            $view = 'backends';
        }
        [, $class] = self::PAGES[$view];
        /** @var Page $page */
        $page = new $class($dns, new Automation($dns), $session, $vars['modulelink']);

        $error = '';
        if (Input::isPost()) {
            try {
                if (!$session->check()) {
                    throw new DnsException('The form has expired. Please try again.');
                }
                [$message, $next] = $page->post(Input::post('action'));
                $session->flash($message);
                Session::redirect($page->url(...$next));
                // the page has begun already
                echo '<div class="successbox">' . Html::e($session->takeFlash()) . ' <a href="' . Html::e($page->url(...$next)) . '">Continue</a></div>';

                return;
            } catch (DnsException $e) {
                $error = $e->getMessage();
            }
        }

        echo '<style>.dnsmanager td,.dnsmanager th{vertical-align:middle}.dnsmanager .break{word-break:break-all}.dnsmanager form{margin:0}</style><div class="dnsmanager">';
        echo '<ul class="nav nav-tabs admin-tabs" style="margin-bottom:15px">';
        foreach (self::PAGES as $key => [$title]) {
            if ($title !== null) {
                $active = $key === $view || ($key === 'zones' && $view === 'zone');
                echo '<li' . ($active ? ' class="active"' : '') . '><a href="' . Html::e($page->url($key)) . '">' . Html::e($title) . '</a></li>';
            }
        }
        echo '</ul>';
        $message = $session->takeFlash();
        echo $error === '' ? '' : '<div class="errorbox">' . Html::e($error) . '</div>';
        echo $message === '' ? '' : '<div class="successbox">' . Html::e($message) . '</div>';
        try {
            $page->show();
        } catch (DnsException $e) {
            echo '<div class="errorbox">' . Html::e($e->getMessage()) . '</div>';
        }
        echo '</div>';
    }
}

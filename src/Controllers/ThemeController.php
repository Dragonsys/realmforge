<?php

declare(strict_types=1);

namespace RealmForge\Controllers;

use RealmForge\Core\Themes;

/**
 * Serves the generated stylesheet of a theme: GET /theme.css?t=<theme>&v=<version> (Themes::css()). What the page links
 * is the same file for everyone who has that theme, and its version is a hash of the text, so it may be cached for a day by
 * a browser or a CDN in front of the site; a change to the theme or the ruleset is a new version and a new address.
 */
final class ThemeController
{
    public function __construct(private Themes $themes)
    {
    }

    /**
     * The theme named by `t`, or, with none named, the server's default (which the admin may change, so it is not kept).
     * A name that is not a theme of the ruleset is a 404.
     */
    public function show(): string
    {
        $named = isset($_GET['t']) && is_string($_GET['t']) ? $_GET['t'] : null;
        $css = $this->themes->css($named ?? $this->themes->defaultKey());
        if ($css === null) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            return "Not found.\n";
        }
        header('Content-Type: text/css; charset=utf-8');
        header('Cache-Control: ' . ($named === null ? 'no-cache' : 'public, max-age=86400'));
        return $css;
    }
}

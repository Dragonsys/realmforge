<?php

declare(strict_types=1);

// The web installer. It deletes this folder when it has finished, and refuses to run once the game is installed.
// See docs/INSTALL.md.

require_once __DIR__ . '/../../src/autoload.php';

$config = \RealmForge\Core\Config::load();
$session = \RealmForge\Core\Session::fromConfig($config);
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
echo (new \RealmForge\Controllers\SetupController($config, $session, new \RealmForge\Core\Csrf($session), __DIR__))
    ->handle((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));

<?php

declare(strict_types=1);

// RealmForge front controller: every request that is not a real file comes here. See src/Core/App.php.

require_once __DIR__ . '/../src/autoload.php';

$config = \RealmForge\Core\Config::load();
date_default_timezone_set((string)$config['app']['timezone']);

try {
    (new \RealmForge\Core\App($config))->handle((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'), (string)($_SERVER['REQUEST_URI'] ?? '/'));
} catch (\Throwable $e) {
    \RealmForge\Core\App::fail($e, (bool)$config['app']['debug']);
}

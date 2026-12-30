<?php

declare(strict_types=1);

use App\Application\Bootstrap;
use App\Http\HealthCheck;
use App\Http\MaintenanceGate;
use App\Http\Request;
use App\Http\Session;

$root = dirname(__DIR__);

if (!is_file($root . '/vendor/autoload.php')) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Abhaengigkeiten fehlen. Bitte im Container 'composer install' ausfuehren.\n";
    exit;
}

require $root . '/vendor/autoload.php';

if (!class_exists(\Sabre\VObject\Reader::class)) {
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Abhaengigkeiten unvollstaendig (sabre/vobject). Bitte im Container 'composer install' ausfuehren.\n";
    exit;
}

try {
    $bootstrap = Bootstrap::create($root);
    $path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    // Docker-Healthcheck: vor Sitzung und Startsperre, ohne Anmeldung (docs/production.md).
    if ($path === '/health') {
        HealthCheck::response($bootstrap->pdo, $bootstrap->config, $root)->send();
        exit;
    }
    // Startsperre, solange die Datenbank nicht eingerichtet ist oder Migrationen ausstehen; Konsole bleibt verfügbar.
    $maintenance = MaintenanceGate::response($bootstrap->pdo, $path, $root . '/migrations');
    if ($maintenance !== null) {
        $maintenance->send();
        exit;
    }
    Session::start($bootstrap->config->sessionName, $bootstrap->config->secureCookies);
    $bootstrap->application($root)->handle(Request::fromGlobals())->send();
} catch (Throwable $exception) {
    error_log((string) $exception);
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Die Anwendung kann derzeit nicht gestartet werden. Bitte Serverprotokoll pruefen.\n";
}

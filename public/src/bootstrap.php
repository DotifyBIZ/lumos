<?php

declare(strict_types=1);

/*
 * Shared start-up for the front controller and the command-line scripts:
 * runtime defaults, the extension check and the class loader. Nothing here
 * touches the database or the request.
 */

if (!defined('LUMOS_ROOT')) {
    define('LUMOS_ROOT', dirname(__DIR__));
}

if (version_compare(PHP_VERSION, '8.2.0', '<')) {
    http_response_code(500);
    echo 'Lumos needs PHP 8.2 or newer.';
    exit(1);
}

$missing = array_filter(
    ['ctype', 'curl', 'dom', 'fileinfo', 'json', 'mbstring', 'openssl', 'pdo_mysql', 'sodium', 'zip'],
    static fn (string $extension): bool => !extension_loaded($extension),
);
if ($missing !== []) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Lumos needs these PHP extensions, which this server does not load: ' . implode(', ', $missing) . '.';
    exit(1);
}

error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
date_default_timezone_set('UTC');
mb_internal_encoding('UTF-8');

require __DIR__ . '/ClassLoader.php';

\Dotify\Lumos\ClassLoader::register('Dotify\\Lumos\\', __DIR__);

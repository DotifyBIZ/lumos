<?php

declare(strict_types=1);

/*
 * The Lumos front controller. Every request that is not a static file is
 * rewritten here (see .htaccess); no other PHP file under this folder is ever
 * executed by the web server.
 */

define('LUMOS_ROOT', __DIR__);

require LUMOS_ROOT . '/src/bootstrap.php';

$app = new \Dotify\Lumos\App(LUMOS_ROOT);
// From cron: php index.php tasks (App::console).
if (PHP_SAPI === 'cli') {
    exit($app->console($argv));
}
$app->run();

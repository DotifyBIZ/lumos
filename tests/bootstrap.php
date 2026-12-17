<?php

declare(strict_types=1);

// Loads Lumos the way index.php does, then Composer for PHPUnit and the test classes.
define('LUMOS_ROOT', dirname(__DIR__) . '/public');

require LUMOS_ROOT . '/src/bootstrap.php';
require dirname(__DIR__) . '/vendor/autoload.php';

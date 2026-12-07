<?php

declare(strict_types=1);

/*
 * The shape of lumos-config.php. The installer writes the real file, so you
 * never need to copy this one. Generate each key with:
 *   php -r "echo 'base64:', base64_encode(random_bytes(32)), PHP_EOL;"
 */

return [
    'db' => [
        'host' => 'localhost',
        'port' => 3306,
        'name' => 'lumos',
        'user' => 'lumos',
        'password' => 'change-me',
        'socket' => '',
    ],
    'app_key' => 'base64:REPLACE_WITH_32_RANDOM_BYTES',
    'token_pepper' => 'base64:REPLACE_WITH_32_RANDOM_BYTES',
    'installed_at' => '1970-01-01T00:00:00+00:00',
];

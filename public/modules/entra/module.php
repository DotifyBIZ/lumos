<?php

declare(strict_types=1);

use Dotify\Lumos\App;
use Dotify\Lumos\Entra\EntraController;
use Dotify\Lumos\Http\Router;

require_once __DIR__ . '/src/EntraException.php';
require_once __DIR__ . '/src/Entra.php';
require_once __DIR__ . '/src/EntraController.php';

/*
 * Sign-in with Microsoft Entra ID. An owner sets the tenant, the app and which Entra group gives which role under
 * Microsoft sign-in; the sign-in page then offers "Sign in with Microsoft". Passwords and passkeys keep working.
 */
return static function (App $app): void {
    $app->events->on('routes.register', static function (array $payload): void {
        /** @var Router $r */
        $r = $payload['router'];
        $owner = ['area' => 'admin', 'owner' => true];
        $r->get('/admin/entra', [EntraController::class, 'edit'], $owner);
        $r->post('/admin/entra', [EntraController::class, 'update'], $owner + ['confirm' => true]);
        $open = ['area' => 'admin', 'auth' => false];
        $r->get('/admin/login/entra', [EntraController::class, 'start'], $open);
        $r->get('/admin/login/entra/callback', [EntraController::class, 'callback'], $open);
    });
    $app->events->addFilter('admin.nav', static fn (array $items): array => [...$items, [
        'group' => $app->translator()->t('System'), 'label' => $app->translator()->t('Microsoft sign-in'), 'path' => '/admin/entra',
        'icon' => 'key', 'permission' => null, 'owner' => true,
    ]]);
    $app->events->addFilter('login.providers', static function (array $providers) use ($app): array {
        if ((new EntraController($app))->entra() === null) {
            return $providers;
        }

        $label = $app->translator()->t('Sign in with Microsoft');

        return [...$providers, ['label' => $label, 'path' => '/admin/login/entra', 'icon' => 'microsoft']];
    });
};

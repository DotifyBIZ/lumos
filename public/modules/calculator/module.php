<?php

declare(strict_types=1);

use Dotify\Lumos\App;
use Dotify\Lumos\Calculator\Calculators;
use Dotify\Lumos\Calculator\CalculatorsController;
use Dotify\Lumos\Http\Router;

require_once __DIR__ . '/src/Formula.php';
require_once __DIR__ . '/src/Calculators.php';
require_once __DIR__ . '/src/CalculatorsController.php';

/*
 * Price calculators built in the admin under Calculators and placed in a page as a block. A visitor ticks and picks;
 * assets/calculator.js works the total out as they go.
 */
return static function (App $app): void {
    $app->events->on('routes.register', static function (array $payload): void {
        /** @var Router $r */
        $r = $payload['router'];
        $admin = ['area' => 'admin', 'permission' => 'calculators.manage'];
        $r->get('/admin/calculators', [CalculatorsController::class, 'index'], $admin);
        $r->post('/admin/calculators', [CalculatorsController::class, 'store'], $admin);
        $r->get('/admin/calculators/{id:\d+}', [CalculatorsController::class, 'edit'], $admin);
        $r->post('/admin/calculators/{id:\d+}', [CalculatorsController::class, 'update'], $admin);
        $r->post('/admin/calculators/{id:\d+}/delete', [CalculatorsController::class, 'delete'], $admin);
    });
    $app->events->addFilter('permissions', static fn (array $groups): array => $groups
        + ['Calculators' => ['calculators.manage' => 'Build price calculators']]);
    $app->events->addFilter('admin.nav', static fn (array $items): array => [...$items, [
        'group' => $app->translator()->t('Content'), 'label' => $app->translator()->t('Calculators'), 'path' => '/admin/calculators',
        'icon' => 'calculator', 'permission' => 'calculators.manage',
    ]]);
    $app->events->addFilter('module.blocks', static function (array $kinds) use ($app): array {
        $items = array_map(static fn (array $one): array => [(string) $one['id'], $one['name']], (new Calculators($app->db()))->all());

        return $items === [] ? $kinds : [...$kinds, [
            'module' => 'calculator', 'label' => $app->translator()->t('Calculator'), 'icon' => 'calculator', 'items' => $items,
        ]];
    });
    $app->events->addFilter('block.calculator', static function (string $html, string $item) use ($app): string {
        $calculator = ctype_digit($item) ? (new Calculators($app->db()))->find((int) $item) : null;

        return $calculator === null ? '' : $app->view([__DIR__ . '/views'])->render('block', ['calculator' => $calculator]);
    });
};

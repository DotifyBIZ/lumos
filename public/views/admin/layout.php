<?php

declare(strict_types=1);

/**
 * The frame of every admin page: the site's name leads, the menu shows only
 * what the user may open, and Lumos signs off small at the bottom.
 * Modules add menu items through the "admin.nav" filter.
 *
 * @var \Dotify\Lumos\View $this
 * @var string $content
 * @var string $title already translated
 */
/** @var \Dotify\Lumos\App $app */
$app = $this->get('app');
$user = $app->auth()->user();
$siteName = $app->settings()->string('site.name', 'Lumos');
$path = $app->request()->path;
$theme = $app->request()->cookies['lumos_theme'] ?? '';
$t = $this->translator();

$items = [
    ['group' => '', 'label' => $t->t('Dashboard'), 'path' => '/admin', 'icon' => 'home', 'permission' => null],
    ['group' => '', 'label' => $t->t('Statistics'), 'path' => '/admin/statistics', 'icon' => 'chart-bar', 'permission' => 'content.view'],
    ['group' => $t->t('People'), 'label' => $t->t('Users'), 'path' => '/admin/users', 'icon' => 'users', 'permission' => 'users.manage'],
    ['group' => $t->t('People'), 'label' => $t->t('Roles'), 'path' => '/admin/roles', 'icon' => 'key', 'permission' => 'roles.manage'],
    ['group' => $t->t('People'), 'label' => $t->t('Visitor accounts'), 'path' => '/admin/members', 'icon' => 'user-circle', 'permission' => 'users.manage'],
    ['group' => $t->t('Content'), 'label' => $t->t('Pages'), 'path' => '/admin/pages', 'icon' => 'document-text', 'permission' => 'content.view'],
    ['group' => $t->t('Content'), 'label' => $t->t('Posts'), 'path' => '/admin/posts', 'icon' => 'newspaper', 'permission' => 'content.view'],
    ...array_map(static fn (array $type): array => [
        'group' => $t->t('Content'), 'label' => $type['plural'], 'path' => '/admin/content/' . $type['key'], 'icon' => 'folder',
        'permission' => 'content.view',
    ], array_values(\Dotify\Lumos\Content\Types::all($app->settings()))),
    ['group' => $t->t('Content'), 'label' => $t->t('Comments'), 'path' => '/admin/comments', 'icon' => 'inbox', 'permission' => 'content.publish'],
    ['group' => $t->t('Content'), 'label' => $t->t('Submissions'), 'path' => '/admin/submissions', 'icon' => 'inbox', 'permission' => 'content.publish'],
    ['group' => $t->t('Content'), 'label' => $t->t('Redirects'), 'path' => '/admin/redirects', 'icon' => 'arrow-uturn-right', 'permission' => 'content.publish'],
    ['group' => $t->t('Content'), 'label' => $t->t('Link check'), 'path' => '/admin/import/links', 'icon' => 'link', 'permission' => 'content.publish'],
    ['group' => $t->t('Content'), 'label' => $t->t('Site search'), 'path' => '/admin/search', 'icon' => 'magnifying-glass', 'permission' => 'content.publish'],
    ['group' => $t->t('Content'), 'label' => $t->t('Media'), 'path' => '/admin/media', 'icon' => 'photo', 'permission' => 'media.upload'],
    ['group' => $t->t('Content'), 'label' => $t->t('Menus'), 'path' => '/admin/menus', 'icon' => 'queue-list', 'permission' => 'menus.manage'],
    ['group' => $t->t('Content'), 'label' => $t->t('Brand'), 'path' => '/admin/brand', 'icon' => 'paint-brush', 'permission' => 'themes.manage'],
    ['group' => $t->t('Content'), 'label' => $t->t('Theme parts'), 'path' => '/admin/theme-parts', 'icon' => 'rectangle-stack', 'permission' => 'themes.manage'],
    ['group' => $t->t('System'), 'label' => $t->t('Content types'), 'path' => '/admin/types', 'icon' => 'rectangle-group', 'permission' => 'settings.manage'],
    ['group' => $t->t('System'), 'label' => $t->t('Settings'), 'path' => '/admin/settings', 'icon' => 'cog-6-tooth', 'permission' => 'settings.manage'],
    ['group' => $t->t('System'), 'label' => $t->t('Cookies'), 'path' => '/admin/cookies', 'icon' => 'clipboard-document-check', 'permission' => 'settings.manage'],
    ['group' => $t->t('System'), 'label' => $t->t('Health'), 'path' => '/admin/health', 'icon' => 'check-circle', 'permission' => 'settings.manage'],
    ['group' => $t->t('System'), 'label' => $t->t('Mail'), 'path' => '/admin/mail', 'icon' => 'envelope', 'permission' => 'settings.manage'],
    ['group' => $t->t('System'), 'label' => $t->t('Activity'), 'path' => '/admin/activity', 'icon' => 'clock', 'permission' => 'audit.view'],
    ['group' => $t->t('System'), 'label' => $t->t('Modules'), 'path' => '/admin/modules', 'icon' => 'puzzle-piece', 'permission' => 'modules.manage'],
    ['group' => $t->t('System'), 'label' => $t->t('API tokens'), 'path' => '/admin/tokens', 'icon' => 'key', 'permission' => 'tokens.manage'],
    ['group' => $t->t('System'), 'label' => $t->t('Import'), 'path' => '/admin/import', 'icon' => 'arrow-down-tray', 'permission' => 'import.run'],
    ['group' => $t->t('System'), 'label' => $t->t('Backups'), 'path' => '/admin/backups', 'icon' => 'archive-box', 'permission' => null, 'owner' => true],
    ['group' => $t->t('System'), 'label' => $t->t('Security'), 'path' => '/admin/security', 'icon' => 'shield-check', 'permission' => null, 'owner' => true],
    ['group' => $t->t('System'), 'label' => $t->t('Privacy'), 'path' => '/admin/privacy', 'icon' => 'finger-print', 'permission' => null, 'owner' => true],
    ['group' => $t->t('System'), 'label' => $t->t('Nox'), 'path' => '/admin/nox', 'icon' => 'signal', 'permission' => null, 'owner' => true],
    ['group' => $t->t('System'), 'label' => $t->t('Packages'), 'path' => '/admin/packages', 'icon' => 'arrow-up-tray', 'permission' => null, 'owner' => true],
];
$items = $app->events->filter('admin.nav', $items);
$groups = [];
foreach (is_array($items) ? $items : [] as $item) {
    $permission = $item['permission'] ?? null;
    if (
        !is_array($item) || !is_string($item['path'] ?? null) || ($permission !== null && !$user?->can((string) $permission))
        || (($item['owner'] ?? false) === true && $user?->isOwner() !== true)
    ) {
        continue;
    }
    $groups[(string) ($item['group'] ?? '')][] = $item;
}
?>
<!doctype html>
<html lang="<?= $this->e($t->locale()) ?>"<?= in_array($theme, ['light', 'dark'], true) ? ' data-theme="' . $theme . '"' : '' ?>>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="csrf-token" content="<?= $this->e($app->csrf()->token()) ?>">
    <title><?= $this->e($title) ?> · <?= $this->e($siteName) ?></title>
    <link rel="stylesheet" href="<?= $this->asset('assets/lumos.css') ?>">
    <script src="<?= $this->asset('assets/webauthn.js') ?>" defer></script>
    <script src="<?= $this->asset('assets/lumos.js') ?>" defer></script>
</head>
<body class="admin">
<a class="skip-link" href="#main"><?= $this->t('Skip to content') ?></a>
<div class="shell" data-shell>
    <aside class="sidebar" id="sidebar" aria-label="<?= $this->t('Main menu') ?>">
        <a class="sidebar__brand" href="<?= $this->url('/admin') ?>">
            <span class="sidebar__site"><?= $this->e($siteName) ?></span>
        </a>
        <nav class="sidebar__nav">
            <?php foreach ($groups as $group => $links) : ?>
                <?php if ($group !== '') : ?><p class="sidebar__group"><?= $this->e($group) ?></p><?php endif; ?>
                <?php foreach ($links as $link) :
                    $href = (string) $link['path'];
                    $current = $href === '/admin' ? $path === '/admin' : ($path === $href || str_starts_with($path, $href . '/'));
                    ?>
            <a class="sidebar__link" href="<?= $this->url($href) ?>"<?= $current ? ' aria-current="page"' : '' ?>>
                <?= $this->icon((string) ($link['icon'] ?? 'squares-2x2')) ?> <?= $this->e((string) ($link['label'] ?? '')) ?>
            </a>
                <?php endforeach; ?>
            <?php endforeach; ?>
        </nav>
        <p class="sidebar__footer"><?= $this->icon('sparkles', 'icon icon--sm') ?> <?= $this->t('Powered by Lumos') ?> <?= $this->e(\Dotify\Lumos\App::VERSION) ?></p>
    </aside>
    <div class="shell__overlay" data-nav-close></div>
    <div class="shell__main">
        <header class="topbar">
            <button class="button button--ghost button--icon topbar__menu" type="button" data-nav-toggle
                aria-controls="sidebar" aria-expanded="false" aria-label="<?= $this->t('Open the menu') ?>">
                <?= $this->icon('bars-3') ?>
            </button>
            <p class="topbar__title"><?= $this->e($title) ?></p>
            <div class="topbar__actions">
                <form class="topbar__search" method="get" action="<?= $this->url('/admin/find') ?>" role="search">
                    <label class="visually-hidden" for="admin-find"><?= $this->t('Search the admin') ?></label>
                    <input class="input" id="admin-find" name="q" type="search" placeholder="<?= $this->t('Search') ?>"
                        value="<?= $path === '/admin/find' ? $this->e($app->request()->queryString('q')) : '' ?>">
                </form>
                <a class="button button--ghost button--small" href="<?= $this->url('/') ?>" target="_blank" rel="noopener">
                    <?= $this->icon('arrow-top-right-on-square', 'icon icon--sm') ?> <span class="topbar__label"><?= $this->t('View site') ?></span>
                </a>
                <button class="button button--ghost button--icon" type="button" data-theme-toggle aria-label="<?= $this->t('Switch between light and dark') ?>">
                    <?= $this->icon('moon') ?>
                </button>
                <?php if ($user !== null) : ?>
                <details class="menu menu--end" data-menu>
                    <summary class="menu__trigger">
                        <span class="avatar avatar--sm" aria-hidden="true"><?= $this->e($user->initials()) ?></span>
                        <span class="visually-hidden"><?= $this->t('Your account') ?></span>
                    </summary>
                    <div class="menu__list">
                        <p class="menu__item text-sm muted"><?= $this->e($user->email) ?></p>
                        <a class="menu__item" href="<?= $this->url('/admin/account') ?>"><?= $this->icon('user-circle') ?> <?= $this->t('Your account') ?></a>
                        <form method="post" action="<?= $this->url('/admin/logout') ?>">
                            <?= $this->insert('partials/csrf') ?>
                            <button class="menu__item" type="submit"><?= $this->icon('arrow-right-on-rectangle') ?> <?= $this->t('Sign out') ?></button>
                        </form>
                    </div>
                </details>
                <?php endif; ?>
            </div>
        </header>
        <main class="page" id="main">
            <?= $this->insert('partials/flashes') ?>
            <?= $content ?>
        </main>
    </div>
</div>
</body>
</html>

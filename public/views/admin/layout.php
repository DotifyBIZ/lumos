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

$g = static fn (string $group, string $label, string $path, string $icon, ?string $permission, bool $owner = false): array
    => ['group' => $group, 'label' => $label, 'path' => $path, 'icon' => $icon, 'permission' => $permission] + ($owner ? ['owner' => true] : []);
$items = [
    $g('', $t->t('Dashboard'), '/admin', 'home', null),
    $g('', $t->t('Statistics'), '/admin/statistics', 'chart-bar', 'content.view'),
    $g('content', $t->t('Pages'), '/admin/pages', 'document-text', 'content.view'),
    $g('content', $t->t('Posts'), '/admin/posts', 'newspaper', 'content.view'),
    ...array_map(static fn (array $type): array => $g(
        'content', $type['plural'], '/admin/content/' . $type['key'], 'folder', 'content.view',
    ), array_values(\Dotify\Lumos\Content\Types::all($app->settings()))),
    $g('content', $t->t('Media'), '/admin/media', 'photo', 'media.upload'),
    $g('content', $t->t('Comments'), '/admin/comments', 'inbox', 'content.publish'),
    $g('content', $t->t('Submissions'), '/admin/submissions', 'inbox', 'content.publish'),
    $g('site', $t->t('Menus'), '/admin/menus', 'queue-list', 'menus.manage'),
    $g('site', $t->t('Brand'), '/admin/brand', 'paint-brush', 'themes.manage'),
    $g('site', $t->t('Theme parts'), '/admin/theme-parts', 'rectangle-stack', 'themes.manage'),
    $g('site', $t->t('Redirects'), '/admin/redirects', 'arrow-uturn-right', 'content.publish'),
    $g('site', $t->t('Site search'), '/admin/search', 'magnifying-glass', 'content.publish'),
    $g('people', $t->t('Users'), '/admin/users', 'users', 'users.manage'),
    $g('people', $t->t('Roles'), '/admin/roles', 'key', 'roles.manage'),
    $g('people', $t->t('Visitor accounts'), '/admin/members', 'user-circle', 'users.manage'),
    $g('settings', $t->t('Settings'), '/admin/settings', 'cog-6-tooth', 'settings.manage'),
    $g('settings', $t->t('Mail'), '/admin/mail', 'envelope', 'settings.manage'),
    $g('settings', $t->t('Cookies'), '/admin/cookies', 'clipboard-document-check', 'settings.manage'),
    $g('settings', $t->t('Privacy'), '/admin/privacy', 'finger-print', null, true),
    $g('settings', $t->t('Security'), '/admin/security', 'shield-check', null, true),
    $g('settings', $t->t('Content types'), '/admin/types', 'rectangle-group', 'settings.manage'),
    $g('settings', $t->t('Modules'), '/admin/modules', 'puzzle-piece', 'modules.manage'),
    $g('maintenance', $t->t('Health'), '/admin/health', 'check-circle', 'settings.manage'),
    $g('maintenance', $t->t('Backups'), '/admin/backups', 'archive-box', null, true),
    $g('maintenance', $t->t('Activity'), '/admin/activity', 'clock', 'audit.view'),
    $g('maintenance', $t->t('Import'), '/admin/import', 'arrow-down-tray', 'import.run'),
    $g('maintenance', $t->t('Link check'), '/admin/import/links', 'link', 'content.publish'),
    $g('maintenance', $t->t('Packages'), '/admin/packages', 'arrow-up-tray', null, true),
    $g('maintenance', $t->t('Nox'), '/admin/nox', 'signal', null, true),
    $g('maintenance', $t->t('API tokens'), '/admin/tokens', 'key', 'tokens.manage'),
];
$items = $app->events->filter('admin.nav', $items);
$sections = \Dotify\Lumos\AdminNav::sections(is_array($items) ? $items : [], $user, $path, $t);
?>
<!doctype html>
<html lang="<?= $this->e($t->locale()) ?>"<?= in_array($theme, ['light', 'dark'], true) ? ' data-theme="' . $theme . '"' : '' ?>>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, interactive-widget=resizes-content">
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
            <?php foreach ($sections as $section) : ?>
                <?php if ($section['title'] === '') : ?>
                    <?php foreach ($section['items'] as $link) : ?>
            <a class="sidebar__link" href="<?= $this->url((string) $link['path']) ?>"<?= $link['current'] ? ' aria-current="page"' : '' ?>>
                <?= $this->icon((string) ($link['icon'] ?? 'squares-2x2')) ?> <?= $this->e((string) ($link['label'] ?? '')) ?>
            </a>
                    <?php endforeach; ?>
                <?php else : ?>
            <details class="sidebar__section" data-nav-group="<?= $this->e($section['key']) ?>"<?= $section['open'] ? ' open' : '' ?>>
                <summary class="sidebar__group"><?= $this->icon('chevron-right', 'icon icon--sm') ?> <?= $this->e($section['title']) ?></summary>
                    <?php foreach ($section['items'] as $link) : ?>
                <a class="sidebar__link" href="<?= $this->url((string) $link['path']) ?>"<?= $link['current'] ? ' aria-current="page"' : '' ?>>
                    <?= $this->icon((string) ($link['icon'] ?? 'squares-2x2')) ?> <?= $this->e((string) ($link['label'] ?? '')) ?>
                </a>
                    <?php endforeach; ?>
            </details>
                <?php endif; ?>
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
                <button class="button button--ghost button--icon topbar__find" type="button" data-search-toggle
                    aria-controls="admin-find-form" aria-expanded="false" aria-label="<?= $this->t('Search') ?>">
                    <?= $this->icon('magnifying-glass') ?>
                </button>
                <form class="topbar__search" id="admin-find-form" method="get" action="<?= $this->url('/admin/find') ?>" role="search">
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
                        <?php $languages = \Dotify\Lumos\Translator::available($app->languageDirectories()); ?>
                        <?php if (count($languages) > 1) : ?>
                        <form method="post" action="<?= $this->url('/admin/account/language') ?>" aria-label="<?= $this->t('Language of the admin') ?>">
                            <?= $this->insert('partials/csrf') ?>
                            <input type="hidden" name="back" value="<?= $this->e($path) ?>">
                            <?php foreach ($languages as $code => $language) : ?>
                            <button class="menu__item" type="submit" name="locale" value="<?= $this->e($code) ?>" lang="<?= $this->e($code) ?>"<?= $user->locale === $code ? ' aria-current="true"' : '' ?>>
                                <?= $this->icon($user->locale === $code ? 'check' : 'language') ?> <?= $this->e($language) ?>
                            </button>
                            <?php endforeach; ?>
                        </form>
                        <?php endif; ?>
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

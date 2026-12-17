<?php

declare(strict_types=1);

/**
 * The menu of one place in the theme, or one of the site's own, in one
 * language. assets/menus.js draws the list from the JSON below and puts it
 * back in the form as JSON.
 *
 * @var \Dotify\Lumos\View $this
 * @var array<string, string> $locations the places the theme names, then the site's own menus, by key
 * @var list<string> $own the keys of the site's own menus
 * @var string|null $location
 * @var string $locale
 * @var list<string> $locales
 * @var list<array{id: string|null, label: string, entry: int|null, url: string|null, depth: int}> $items
 * @var list<array{id: int, title: string, depth: int, draft: bool}> $pages in this language
 * @var string $version
 * @var mixed $base the menu as it was opened, which a later save merges from
 * @var array<string, string> $yours by item id, what this person had in items that clashed with someone else's save
 * @var string|null $error already translated
 */
$this->layout('admin/layout', ['title' => $this->translator()->t('Menus')]);
$t = $this->translator();
$link = fn (string $place, string $language): string => $this->url('/admin/menus', ['location' => $place, 'locale' => $language]);
?>
<header class="page__header">
    <h1 class="page__title"><?= $this->t('Menus') ?></h1>
    <form class="page__actions cluster" method="post" action="<?= $this->url('/admin/menus/new') ?>">
        <?= $this->insert('partials/csrf') ?>
        <label class="visually-hidden" for="menu-name"><?= $this->t('Name of the new menu') ?></label>
        <input class="input" id="menu-name" name="name" required maxlength="60" autocomplete="off" placeholder="<?= $this->t('Name of the new menu') ?>">
        <button class="button button--secondary" type="submit"><?= $this->icon('plus') ?> <?= $this->t('Add a menu') ?></button>
    </form>
</header>
<?php if ($location === null) : ?>
<div class="empty">
    <p class="empty__title"><?= $this->t('This theme shows no menus') ?></p>
</div>
<?php else : ?>
<div class="page__body stack">
    <nav class="tabs" aria-label="<?= $this->t('Places in the theme') ?>">
        <?php foreach ($locations as $key => $name) : ?>
        <a class="tabs__tab" href="<?= $this->e($link($key, $locale)) ?>"<?= $key === $location ? ' aria-current="page"' : '' ?>><?= $this->e($name) ?></a>
        <?php endforeach; ?>
    </nav>
    <?php if (count($locales) > 1) : ?>
    <nav class="cluster" aria-label="<?= $this->t('Language') ?>">
        <?php foreach ($locales as $code) : ?>
        <a class="button button--small <?= $code === $locale ? 'button--secondary' : 'button--ghost' ?>" href="<?= $this->e($link($location, $code)) ?>"
            <?= $code === $locale ? ' aria-current="page"' : '' ?>><?= $this->e(strtoupper($code)) ?></a>
        <?php endforeach; ?>
    </nav>
    <?php endif; ?>
    <?php if ($error !== null) : ?>
    <div class="alert alert--danger" role="alert"><?= $this->icon('x-circle') ?><div><p class="alert__text"><?= $this->e($error) ?></p></div></div>
    <?php endif; ?>
    <section class="card">
        <form class="card__body form" method="post" action="<?= $this->url('/admin/menus') ?>" data-menu-form>
            <?= $this->insert('partials/csrf') ?>
            <input type="hidden" name="location" value="<?= $this->e($location) ?>">
            <input type="hidden" name="locale" value="<?= $this->e($locale) ?>">
            <input type="hidden" name="version" value="<?= $this->e($version) ?>">
            <input type="hidden" name="base" value="<?= $this->e((string) json_encode($base, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) ?>">
            <input type="hidden" name="items" data-menu-items>
            <ol class="menu-editor" data-menu-list></ol>
            <div class="menu-editor__add">
                <label class="visually-hidden" for="menu-page"><?= $this->t('Page') ?></label>
                <select class="select" id="menu-page" data-menu-page>
                    <?php foreach ($pages as $page) : ?>
                    <option value="<?= $page['id'] ?>"><?= str_repeat('— ', $page['depth']) . $this->e($page['title']) . ($page['draft'] ? ' (' . $this->t('draft') . ')' : '') ?></option>
                    <?php endforeach; ?>
                </select>
                <button class="button button--secondary" type="button" data-menu-add-page<?= $pages === [] ? ' disabled' : '' ?>><?= $this->icon('plus') ?> <?= $this->t('Add the page') ?></button>
                <button class="button button--ghost" type="button" data-menu-add-link><?= $this->icon('link') ?> <?= $this->t('Add a link') ?></button>
            </div>
            <div class="form-actions">
                <button class="button button--primary" type="submit"><?= $this->t('Save the menu') ?></button>
            </div>
        </form>
    </section>
    <?php if (in_array($location, $own, true)) : ?>
    <form method="post" action="<?= $this->url('/admin/menus/delete') ?>"
        data-confirm="<?= $this->t('Delete %s? This cannot be undone.', $locations[$location]) ?>">
        <?= $this->insert('partials/csrf') ?>
        <input type="hidden" name="location" value="<?= $this->e($location) ?>">
        <button class="button button--ghost button--small" type="submit"><?= $this->icon('trash', 'icon icon--sm') ?> <?= $this->t('Delete') ?></button>
    </form>
    <?php endif; ?>
</div>
<script type="application/json" id="menu-config"><?= json_encode([
    'items' => $items,
    'changed' => $error !== null,
    'yours' => (object) $yours,
    'pages' => $pages,
    'sprite' => $this->asset('assets/icons.svg'),
    'strings' => [
        'address' => $t->t('Address'),
        'clash' => $t->t('Changed on both sides: theirs is kept'),
        'yours' => $t->t('Your version: %s'),
        'addressExample' => $t->t('https://… or /contact'),
        'draft' => $t->t('Draft'),
        'indent' => $t->t('Move below the item above'),
        'label' => $t->t('Label'),
        'hidden' => $t->t('Hidden until published'),
        'moveDown' => $t->t('Move down'),
        'moveUp' => $t->t('Move up'),
        'outdent' => $t->t('Move one level up'),
        'page' => $t->t('Page'),
        'remove' => $t->t('Delete'),
    ],
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) ?></script>
<script src="<?= $this->asset('assets/menus.js') ?>" defer></script>
<?php endif; ?>

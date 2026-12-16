<?php

declare(strict_types=1);

/**
 * A new page: its title and place, then on to the page editor.
 *
 * @var \Dotify\Lumos\View $this
 * @var array<string, string> $errors already translated
 * @var array<string, mixed> $old
 * @var list<array{id: int, locale: string, path: string, title: string}> $pages
 * @var list<string> $locales
 */
$this->layout('admin/layout', ['title' => $this->translator()->t('New page')]);
$value = static fn (string $key): string => is_string($old[$key] ?? null) ? $old[$key] : '';
$languages = count($locales) > 1;
?>
<header class="page__header">
    <div>
        <p class="text-sm"><a href="<?= $this->url('/admin/pages') ?>"><?= $this->icon('arrow-left', 'icon icon--sm') ?> <?= $this->t('Pages') ?></a></p>
        <h1 class="page__title"><?= $this->t('New page') ?></h1>
    </div>
</header>
<div class="page__body">
    <section class="card">
        <form class="card__body form" method="post" action="<?= $this->url('/admin/pages') ?>">
            <?= $this->insert('partials/csrf') ?>
            <div class="field">
                <label class="field__label" for="title"><?= $this->t('Title') ?></label>
                <input class="input" id="title" name="title" required maxlength="300" autocomplete="off" autofocus
                    value="<?= $this->e($value('title')) ?>"<?= isset($errors['title']) || isset($errors['slug']) ? ' aria-invalid="true" aria-describedby="title-error"' : '' ?>>
                <?= $this->insert('partials/error', ['message' => $errors['title'] ?? $errors['slug'] ?? null, 'id' => 'title-error']) ?>
            </div>
            <div class="grid grid--2">
                <?php if ($languages) : ?>
                <div class="field">
                    <label class="field__label" for="locale"><?= $this->t('Language') ?></label>
                    <select class="select" id="locale" name="locale">
                        <?php foreach ($locales as $locale) : ?>
                        <option value="<?= $this->e($locale) ?>"<?= $value('locale') === $locale ? ' selected' : '' ?>><?= $this->e(strtoupper($locale)) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?= $this->insert('partials/error', ['message' => $errors['locale'] ?? null, 'id' => 'locale-error']) ?>
                </div>
                <?php endif; ?>
                <div class="field">
                    <label class="field__label" for="parent_id"><?= $this->t('Parent page') ?></label>
                    <select class="select" id="parent_id" name="parent_id"<?= isset($errors['parent_id']) ? ' aria-invalid="true" aria-describedby="parent-error"' : '' ?>>
                        <option value=""><?= $this->t('None: a top-level page') ?></option>
                        <?php foreach ($pages as $page) : ?>
                        <option value="<?= $page['id'] ?>"<?= $value('parent_id') === (string) $page['id'] ? ' selected' : '' ?>>
                            <?= str_repeat('— ', substr_count($page['path'], '/') - 1) . $this->e($page['title']) . ($languages ? ' (' . $this->e(strtoupper($page['locale'])) . ')' : '') ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                    <?= $this->insert('partials/error', ['message' => $errors['parent_id'] ?? null, 'id' => 'parent-error']) ?>
                </div>
                <div class="field">
                    <label class="field__label" for="from"><?= $this->t('Start from') ?></label>
                    <select class="select" id="from" name="from">
                        <option value=""><?= $this->t('An empty page') ?></option>
                        <?php foreach ($pages as $page) : ?>
                        <option value="<?= $page['id'] ?>"<?= $value('from') === (string) $page['id'] ? ' selected' : '' ?>>
                            <?= $this->e($page['title']) . ($languages ? ' (' . $this->e(strtoupper($page['locale'])) . ')' : '') ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <div class="form-actions">
                <button class="button button--primary" type="submit"><?= $this->t('Create and open the editor') ?></button>
                <a class="button button--ghost" href="<?= $this->url('/admin/pages') ?>"><?= $this->t('Cancel') ?></a>
            </div>
        </form>
    </section>
</div>

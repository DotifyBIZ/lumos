<?php

declare(strict_types=1);

/**
 * Every category and tag, and the forms for the one chosen: its name and address, merging it into another, deleting it.
 *
 * @var \Dotify\Lumos\View $this
 * @var array{id: int, taxonomy: string, locale: string, name: string, slug: string}|null $term the one edited
 * @var list<array{id: int, taxonomy: string, locale: string, name: string, slug: string, entries: int}> $terms
 * @var list<array{id: int, taxonomy: string, locale: string, name: string, slug: string, entries: int}> $others
 * @var array{name: string, slug: string} $values
 * @var array<string, string> $errors already translated
 * @var bool $languages the site has more than one
 * @var \Closure(string): string $home a language's address prefix
 */
$t = $this->translator();
$kinds = ['category' => $t->t('Category'), 'tag' => $t->t('Tag')];
$this->layout('admin/layout', ['title' => $term === null ? $t->t('Categories and tags') : $term['name']]);
$invalid = static fn (string $key): string => isset($errors[$key]) ? ' aria-invalid="true" aria-describedby="' . $key . '-error"' : '';
$error = fn (string $key): string => $this->insert('partials/error', ['message' => $errors[$key] ?? null, 'id' => $key . '-error']);
?>
<header class="page__header">
    <div>
        <p class="text-sm"><a href="<?= $this->url($term === null ? '/admin/posts' : '/admin/terms') ?>"><?= $this->icon('arrow-left', 'icon icon--sm') ?>
            <?= $term === null ? $this->t('Posts') : $this->t('Categories and tags') ?></a></p>
        <h1 class="page__title"><?= $term === null ? $this->t('Categories and tags') : $this->e($term['name']) ?></h1>
    </div>
</header>
<div class="page__body stack">
    <?php if ($term === null) : ?>
        <?php if ($terms === []) : ?>
    <p class="muted"><?= $this->t('No categories or tags yet.') ?></p>
        <?php else : ?>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th scope="col"><?= $this->t('Display name') ?></th>
                    <th scope="col"><?= $this->t('Kind') ?></th>
                    <th scope="col"><?= $this->t('Address') ?></th>
                    <th scope="col"><?= $this->t('Posts') ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($terms as $one) : ?>
                <tr>
                    <td>
                        <a class="table__primary" href="<?= $this->url('/admin/terms/' . $one['id']) ?>"><?= $this->e($one['name']) ?></a>
                        <?php if ($languages) : ?><span class="badge badge--neutral"><?= $this->e(strtoupper($one['locale'])) ?></span><?php endif; ?>
                    </td>
                    <td><?= $this->e($kinds[$one['taxonomy']] ?? $one['taxonomy']) ?></td>
                    <td><code><?= $this->e($home($one['locale']) . '/' . $one['taxonomy'] . '/' . $one['slug']) ?></code></td>
                    <td><?= $one['entries'] ?></td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
        <?php endif; ?>
    <?php else : ?>
    <section class="card">
        <form class="card__body form" method="post" action="<?= $this->url('/admin/terms/' . $term['id']) ?>">
            <?= $this->insert('partials/csrf') ?>
            <div class="grid grid--2">
                <div class="field">
                    <label class="field__label" for="name"><?= $this->t('Display name') ?></label>
                    <input class="input" id="name" name="name" required maxlength="100" autocomplete="off"
                        value="<?= $this->e($values['name']) ?>"<?= $invalid('name') ?>>
                    <?= $error('name') ?>
                </div>
                <div class="field">
                    <label class="field__label" for="slug"><?= $this->t('Address') ?></label>
                    <input class="input" id="slug" name="slug" maxlength="100" autocomplete="off" spellcheck="false"
                        title="<?= $this->t('The old address leads to the new one') ?>"
                        value="<?= $this->e($values['slug']) ?>"<?= $invalid('slug') ?>>
                    <?= $error('slug') ?>
                </div>
            </div>
            <div class="form-actions">
                <button class="button button--primary" type="submit"><?= $this->t('Save') ?></button>
            </div>
        </form>
    </section>
        <?php if ($others !== []) : ?>
    <section class="card">
        <form class="card__body form" method="post" action="<?= $this->url('/admin/terms/' . $term['id']) ?>"
            data-confirm="<?= $this->t('Merge “%s” into the one chosen? This cannot be undone.', $term['name']) ?>">
            <?= $this->insert('partials/csrf') ?>
            <div class="field">
                <label class="field__label" for="into"><?= $this->t('Merge into') ?></label>
                <select class="select" id="into" name="into" required<?= $invalid('into') ?>>
                    <option value=""></option>
                    <?php foreach ($others as $one) : ?>
                    <option value="<?= $one['id'] ?>"><?= $this->e($one['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <?= $error('into') ?>
            </div>
            <div class="form-actions">
                <button class="button button--secondary" type="submit"><?= $this->t('Merge') ?></button>
            </div>
        </form>
    </section>
        <?php endif; ?>
    <form method="post" action="<?= $this->url('/admin/terms/' . $term['id'] . '/delete') ?>"
        data-confirm="<?= $this->t('Delete “%s”? Its posts stay.', $term['name']) ?>">
        <?= $this->insert('partials/csrf') ?>
        <button class="button button--ghost button--small" type="submit"><?= $this->icon('trash', 'icon icon--sm') ?> <?= $this->t('Delete') ?></button>
    </form>
    <?php endif; ?>
</div>

<?php

declare(strict_types=1);

/**
 * The site's brand: its icon, its colours, and its own fonts, added by name from Google Fonts and served from the site.
 *
 * @var \Dotify\Lumos\View $this
 * @var array{id: int, src: string}|null $favicon
 * @var list<array{key: string, name: string, value: string}> $colors
 * @var list<array{family: string, faces: list<array{style: string, weight: string, range: string, file: string}>}> $fonts
 * @var array<string, string> $errors already translated
 * @var string $typed
 */
$this->layout('admin/layout', ['title' => $this->translator()->t('Brand')]);
?>
<header class="page__header">
    <div>
        <h1 class="page__title"><?= $this->t('Brand') ?></h1>
    </div>
</header>
<div class="page__body stack">
    <?php if (isset($errors['colors'])) : ?>
    <div class="alert alert--danger" role="alert"><?= $this->icon('x-circle') ?><div><p class="alert__text"><?= $this->e($errors['colors']) ?></p></div></div>
    <?php endif; ?>
    <section class="card">
        <form class="card__body form" method="post" action="<?= $this->url('/admin/brand') ?>">
            <?= $this->insert('partials/csrf') ?>
            <?= $this->insert('partials/image-field', [
                'name' => 'favicon', 'label' => $this->translator()->t('Site icon'), 'image' => $favicon,
                'error' => $this->insert('partials/error', ['message' => $errors['favicon'] ?? null, 'id' => 'favicon-error']),
            ]) ?>
            <p class="field__label"><?= $this->t('Colours') ?></p>
            <div class="table-wrap">
                <table class="table">
                    <tbody>
                        <?php foreach ([...$colors, ['key' => '', 'name' => '', 'value' => '#000000'], ['key' => '', 'name' => '', 'value' => '#000000']] as $color) : ?>
                        <?php $hex = preg_match('/^#[0-9a-fA-F]{6}$/D', $color['value']) === 1; ?>
                        <tr>
                            <td class="brand__swatch">
                                <input type="hidden" name="color_key[]" value="<?= $this->e($color['key']) ?>">
                                <?php /* A colour picker holds #rrggbb only: one with transparency stays as text. */ ?>
                                <input class="<?= $hex ? 'brand__color' : 'input' ?>" type="<?= $hex ? 'color' : 'text' ?>" name="color_value[]"
                                    aria-label="<?= $this->t('Colour') ?>" maxlength="60" value="<?= $this->e($color['value']) ?>">
                            </td>
                            <td><input class="input" name="color_name[]" maxlength="60" aria-label="<?= $this->t('Colour name') ?>"
                                placeholder="<?= $this->t('Colour name') ?>" value="<?= $this->e($color['name']) ?>"></td>
                            <td class="text-sm"><?php if ($color['key'] !== '') : ?><code>var(--l-c-<?= $this->e($color['key']) ?>)</code><?php endif; ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="form-actions">
                <button class="button button--primary" type="submit"><?= $this->t('Save') ?></button>
            </div>
        </form>
    </section>
    <section class="card">
        <div class="card__body stack">
            <h2 class="card__title"><?= $this->t('Fonts') ?></h2>
            <?php if ($fonts !== []) : ?>
            <div class="table-wrap">
                <table class="table">
                    <tbody>
                        <?php foreach ($fonts as $font) : ?>
                        <tr>
                            <td class="table__primary"><?= $this->e($font['family']) ?></td>
                            <td class="text-sm"><?= $this->e($this->translator()->plural('%d file', '%d files', count($font['faces']))) ?></td>
                            <td>
                                <form method="post" action="<?= $this->url('/admin/brand/fonts/delete') ?>" data-confirm="<?= $this->t('Delete %s? This cannot be undone.', $font['family']) ?>">
                                    <?= $this->insert('partials/csrf') ?>
                                    <input type="hidden" name="family" value="<?= $this->e($font['family']) ?>">
                                    <button class="button button--ghost button--small button--icon" type="submit" aria-label="<?= $this->t('Delete') ?>" title="<?= $this->t('Delete') ?>"><?= $this->icon('trash', 'icon icon--sm') ?></button>
                                </form>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
            <form class="form" method="post" action="<?= $this->url('/admin/brand/fonts') ?>">
                <?= $this->insert('partials/csrf') ?>
                <div class="cluster">
                    <label class="visually-hidden" for="family"><?= $this->t('Font name') ?></label>
                    <input class="input" id="family" name="family" required maxlength="60" placeholder="<?= $this->t('Font name') ?>"
                        title="<?= $this->t('As Google Fonts writes it, such as Montserrat') ?>" value="<?= $this->e($typed) ?>"<?= isset($errors['family']) ? ' aria-invalid="true" aria-describedby="family-error"' : '' ?>>
                    <button class="button button--primary" type="submit"><?= $this->icon('plus') ?> <?= $this->t('Add') ?></button>
                </div>
                <?= $this->insert('partials/error', ['message' => $errors['family'] ?? null, 'id' => 'family-error']) ?>
            </form>
        </div>
    </section>
</div>

<?php

declare(strict_types=1);

/**
 * The site's brand: its own fonts, added by name from Google Fonts and served from the site.
 *
 * @var \Dotify\Lumos\View $this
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

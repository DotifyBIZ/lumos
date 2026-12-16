<?php

declare(strict_types=1);

/**
 * An image from the media library, sent as its id: assets/lumos.js opens a
 * dialog of the library's images to choose from. Without the script the
 * chosen one stays as it is. With any, any file of the library, shown by
 * its name.
 *
 * @var \Dotify\Lumos\View $this
 * @var string $name the field's name
 * @var string $label
 * @var array{id: int, src: string, name?: string}|null $image the chosen one
 * @var bool $any optional: any file, not only an image
 * @var string $error its error, drawn
 */
$any ??= false;
$isImage = $image !== null && preg_match('/\.(jpe?g|png|gif|webp|avif|svg)$/i', $image['src']) === 1;
?>
<div class="field" data-image-field<?= $any ? ' data-any' : '' ?> data-library="<?= $this->url('/admin/media/library') ?>"
    data-empty="<?= $this->t('No images yet. Upload them in the media library.') ?>">
    <span class="field__label" id="<?= $this->e($name) ?>-label"><?= $this->e($label) ?></span>
    <input type="hidden" name="<?= $this->e($name) ?>" value="<?= $image['id'] ?? '' ?>" data-image-value>
    <img class="image-field__preview" alt="" data-image-preview<?= !$isImage && ($any || $image === null) ? ' hidden' : ' src="' . $this->url($image['src'] ?? '') . '"' ?>>
    <?php if ($any) : ?>
    <span class="text-sm" data-image-name><?= $this->e($image['name'] ?? '') ?></span>
    <?php endif; ?>
    <div class="cluster">
        <button class="button button--secondary button--small" type="button" aria-describedby="<?= $this->e($name) ?>-label" data-image-choose>
            <?= $this->icon('photo', 'icon icon--sm') ?> <?= $any ? $this->t('Choose a file') : $this->t('Choose an image') ?>
        </button>
        <button class="button button--ghost button--small button--icon" type="button" aria-label="<?= $this->t('Remove the image') ?>"
            title="<?= $this->t('Remove the image') ?>" data-image-unset<?= $image === null ? ' hidden' : '' ?>><?= $this->icon('x-mark') ?></button>
    </div>
    <?= $error ?>
    <dialog class="dialog image-picker" data-image-picker aria-labelledby="<?= $this->e($name) ?>-picker">
        <div class="dialog__header">
            <h2 class="dialog__title" id="<?= $this->e($name) ?>-picker"><?= $this->t('Choose an image') ?></h2>
            <button class="button button--ghost button--icon" type="button" aria-label="<?= $this->t('Close') ?>" data-image-close><?= $this->icon('x-mark') ?></button>
        </div>
        <input class="input" type="search" data-image-search placeholder="<?= $this->t('Search') ?>" aria-label="<?= $this->t('Search') ?>">
        <div class="media-grid image-picker__grid" data-image-grid></div>
        <div class="dialog__actions">
            <button class="button button--secondary" type="button" data-image-more hidden><?= $this->t('Show more') ?></button>
        </div>
    </dialog>
</div>

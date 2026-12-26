<?php

declare(strict_types=1);

/**
 * One file: a preview, its description, where it is used and the way to delete it.
 *
 * @var \Dotify\Lumos\View $this
 * @var array{id: int, path: string, filename: string, mime: string, size: int, width: int|null, height: int|null, alt: string} $item
 * @var list<array{string, string, string}> $uses kind, title and admin address of each place
 * @var bool $canManage may delete the file
 * @var bool $mayEdit may change the description
 */
$this->layout('admin/layout', ['title' => $item['filename']]);
$url = $this->url(\Dotify\Lumos\Media\Media::urlPath($item));
$size = $item['size'] >= 1048576 ? round($item['size'] / 1048576, 1) . ' MB' : max(1, (int) round($item['size'] / 1024)) . ' KB';
?>
<header class="page__header">
    <div>
        <p class="text-sm"><a href="<?= $this->url('/admin/media') ?>"><?= $this->icon('arrow-left', 'icon icon--sm') ?> <?= $this->t('Media') ?></a></p>
        <h1 class="page__title"><?= $this->e($item['filename']) ?></h1>
    </div>
</header>
<section class="card">
    <div class="card__body stack">
        <a href="<?= $url ?>" target="_blank" rel="noopener">
            <?php if (str_starts_with($item['mime'], 'image/')) : ?>
            <img class="media-detail__preview" src="<?= $url ?>" alt="<?= $this->e($item['alt']) ?>" width="<?= $item['width'] ?>" height="<?= $item['height'] ?>">
            <?php else : ?>
            <span class="media-tile__thumb cluster"><?= $this->icon('document', 'icon icon--lg') ?></span>
            <?php endif; ?>
        </a>
        <p><?= $item['width'] !== null ? $item['width'] . ' × ' . $item['height'] . ' · ' : '' ?><?= $this->e($size) ?> · <?= $item['mime'] === 'application/json' ? $this->t('Lottie animation') : $this->e($item['mime']) ?></p>
        <?php if ($mayEdit) : ?>
        <form class="form" method="post" action="<?= $this->url('/admin/media/' . $item['id'] . '/alt') ?>">
            <?= $this->insert('partials/csrf') ?>
            <input type="hidden" name="base" value="<?= $this->e($item['alt']) ?>">
            <label class="field__label" for="alt"><?= $this->t('Description') ?></label>
            <div class="input-group">
                <input class="input" id="alt" name="alt" maxlength="500" value="<?= $this->e($item['alt']) ?>">
                <button class="button button--primary" type="submit"><?= $this->t('Save') ?></button>
            </div>
        </form>
        <?php endif; ?>
        <?php if ($uses !== []) : ?>
        <h2><?= $this->t('Used in') ?></h2>
        <ul class="stack">
            <?php foreach ($uses as [$kind, $title, $href]) : ?>
            <li><a href="<?= $this->url($href) ?>"><?= $this->e($title) ?></a> <span class="muted"><?= $this->e($kind) ?></span></li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>
    </div>
    <?php if ($canManage) : ?>
    <div class="card__footer cluster">
        <a class="button button--danger" href="<?= $this->url('/admin/media/' . $item['id'] . '/delete') ?>"><?= $this->icon('trash', 'icon icon--sm') ?> <?= $this->t('Delete') ?></a>
    </div>
    <?php endif; ?>
</section>

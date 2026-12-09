<?php

declare(strict_types=1);

/**
 * The media library: upload by dropping files or choosing them, then a grid of everything uploaded.
 *
 * @var \Dotify\Lumos\View $this
 * @var list<array{id: int, path: string, filename: string, mime: string, size: int, width: int|null, height: int|null,
 *     alt: string, uploaded_by: int|null, created_at: string}> $items
 * @var int $page
 * @var bool $hasMore
 * @var string $search
 * @var bool $canManage may change and delete every file
 * @var int $userId the signed-in user, who may change their own files
 * @var int $maxMb
 */
$this->layout('admin/layout', ['title' => $this->translator()->t('Media')]);
$accept = '.' . implode(',.', array_keys(\Dotify\Lumos\Media\Media::TYPES));
$query = static fn (int $number): array => array_filter(['q' => $search, 'page' => $number]);
$size = static fn (int $bytes): string => $bytes >= 1048576 ? round($bytes / 1048576, 1) . ' MB' : max(1, (int) round($bytes / 1024)) . ' KB';
?>
<header class="page__header">
    <div>
        <h1 class="page__title"><?= $this->t('Media') ?></h1>
        <p class="page__subtitle"><?= $this->t('Images and PDF files for your pages.') ?></p>
    </div>
    <form class="page__actions" method="get" action="<?= $this->url('/admin/media') ?>" role="search">
        <label class="visually-hidden" for="q"><?= $this->t('Search files') ?></label>
        <input class="input" id="q" name="q" type="search" value="<?= $this->e($search) ?>" placeholder="<?= $this->t('File name or description') ?>">
        <button class="button button--secondary" type="submit"><?= $this->t('Search') ?></button>
    </form>
</header>
<form class="stack" method="post" action="<?= $this->url('/admin/media') ?>" enctype="multipart/form-data" data-upload
    data-failed="<?= $this->t('The upload failed.') ?>">
    <?= $this->insert('partials/csrf') ?>
    <div class="dropzone" data-dropzone>
        <?= $this->icon('cloud-arrow-up') ?>
        <p><strong><?= $this->t('Drop files here') ?></strong></p>
        <p class="text-sm"><?= $this->t('JPG, PNG, GIF, WebP, AVIF, SVG or PDF, up to %d MB each.', $maxMb) ?></p>
        <label class="visually-hidden" for="files"><?= $this->t('Choose files') ?></label>
        <input class="input" id="files" name="files[]" type="file" multiple required accept="<?= $this->e($accept) ?>" data-upload-input>
        <button class="button button--primary" type="submit" data-upload-submit><?= $this->icon('arrow-up-tray', 'icon icon--sm') ?> <?= $this->t('Upload') ?></button>
    </div>
    <p class="field__error" role="alert" data-upload-error hidden></p>
</form>
<?php if ($items === []) : ?>
<div class="empty">
    <?php if ($search !== '') : ?>
    <p class="empty__title"><?= $this->t('Nothing found') ?></p>
    <p class="empty__text"><?= $this->t('No file matches “%s”.', $search) ?></p>
    <?php else : ?>
    <p class="empty__title"><?= $this->t('No files yet') ?></p>
    <p class="empty__text"><?= $this->t('Upload an image or a PDF and it shows up here.') ?></p>
    <?php endif; ?>
</div>
<?php else : ?>
<div class="media-grid">
    <?php foreach ($items as $item) :
        $url = $this->url(\Dotify\Lumos\Media\Media::urlPath($item));
        $mayEdit = $canManage || $item['uploaded_by'] === $userId;
        ?>
    <div class="media-tile">
        <a href="<?= $url ?>" target="_blank" rel="noopener">
            <?php if ($item['width'] !== null) : ?>
            <img class="media-tile__thumb" src="<?= $url ?>" alt="<?= $this->e($item['alt']) ?>" width="<?= $item['width'] ?>" height="<?= $item['height'] ?>" loading="lazy">
            <?php else : ?>
            <span class="media-tile__thumb cluster"><?= $this->icon('document', 'icon icon--lg') ?></span>
            <?php endif; ?>
        </a>
        <p class="media-tile__name" title="<?= $this->e($item['filename']) ?>"><?= $this->e($item['filename']) ?></p>
        <p class="media-tile__meta"><?= $item['width'] !== null ? $item['width'] . ' × ' . $item['height'] . ' · ' : '' ?><?= $this->e($size($item['size'])) ?></p>
        <?php if ($mayEdit) : ?>
        <form class="input-group" method="post" action="<?= $this->url('/admin/media/' . $item['id'] . '/alt') ?>">
            <?= $this->insert('partials/csrf') ?>
            <label class="visually-hidden" for="alt-<?= $item['id'] ?>"><?= $this->t('Description of %s', $item['filename']) ?></label>
            <input class="input" id="alt-<?= $item['id'] ?>" name="alt" maxlength="500" value="<?= $this->e($item['alt']) ?>" placeholder="<?= $this->t('Description') ?>">
            <button class="button button--secondary button--small" type="submit"><?= $this->t('Save') ?></button>
        </form>
        <?php endif; ?>
        <?php if ($canManage) : ?>
        <form method="post" action="<?= $this->url('/admin/media/' . $item['id'] . '/delete') ?>"
            data-confirm="<?= $this->t('Delete %s? This cannot be undone.', $item['filename']) ?>">
            <?= $this->insert('partials/csrf') ?>
            <button class="button button--ghost button--small" type="submit"><?= $this->icon('trash', 'icon icon--sm') ?> <?= $this->t('Delete') ?></button>
        </form>
        <?php endif; ?>
    </div>
    <?php endforeach; ?>
</div>
<nav class="pagination" aria-label="<?= $this->t('Pages') ?>">
    <?php if ($page > 1) : ?>
    <a href="<?= $this->url('/admin/media', $query($page - 1)) ?>"><?= $this->icon('chevron-left', 'icon icon--sm') ?> <?= $this->t('Newer') ?></a>
    <?php endif; ?>
    <span aria-current="page"><?= $page ?></span>
    <?php if ($hasMore) : ?>
    <a href="<?= $this->url('/admin/media', $query($page + 1)) ?>"><?= $this->t('Older') ?> <?= $this->icon('chevron-right', 'icon icon--sm') ?></a>
    <?php endif; ?>
</nav>
<?php endif; ?>

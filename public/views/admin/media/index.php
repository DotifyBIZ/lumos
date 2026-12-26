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
 * @var int $maxMb
 */
$this->layout('admin/layout', ['title' => $this->translator()->t('Media')]);
// image/* has a phone offer its camera as well as the library; capture is left out, which would force the camera.
$accept = 'image/*,application/pdf,.json';
$query = static fn (int $number): array => array_filter(['q' => $search, 'page' => $number]);
$size = static fn (int $bytes): string => $bytes >= 1048576 ? round($bytes / 1048576, 1) . ' MB' : max(1, (int) round($bytes / 1024)) . ' KB';
?>
<header class="page__header">
    <div>
        <h1 class="page__title"><?= $this->t('Media') ?></h1>
    </div>
    <form class="page__actions input-group" method="get" action="<?= $this->url('/admin/media') ?>" role="search">
        <label class="visually-hidden" for="q"><?= $this->t('Search files') ?></label>
        <input class="input" id="q" name="q" type="search" value="<?= $this->e($search) ?>" placeholder="<?= $this->t('File name or description') ?>">
        <button class="button button--secondary" type="submit"><?= $this->t('Search') ?></button>
    </form>
</header>
<form class="stack" method="post" action="<?= $this->url('/admin/media') ?>" enctype="multipart/form-data" data-upload
    data-failed="<?= $this->t('The upload failed.') ?>" data-progress="<?= $this->t('Uploading %d of %d') ?>" data-longest="<?= \Dotify\Lumos\Media\Media::LONGEST ?>">
    <?= $this->insert('partials/csrf') ?>
    <div class="dropzone" data-dropzone>
        <?= $this->icon('cloud-arrow-up') ?>
        <p><strong><?= $this->t('Drop files here') ?></strong></p>
        <p class="text-sm"><?= $this->t('JPG, PNG, GIF, WebP, AVIF, SVG, PDF or Lottie JSON, up to %d MB each.', $maxMb) ?></p>
        <?= $this->insert('partials/file-pick', ['id' => 'files', 'name' => 'files[]', 'label' => $this->translator()->t('Choose files'), 'accept' => $accept, 'multiple' => true, 'attributes' => 'data-upload-input']) ?>
        <button class="button button--primary" type="submit" data-upload-submit><?= $this->icon('arrow-up-tray', 'icon icon--sm') ?> <?= $this->t('Upload') ?></button>
    </div>
    <p class="text-sm" role="status" data-upload-status hidden></p>
    <p class="field__error" role="alert" data-upload-error hidden></p>
</form>
<?php if ($items === []) : ?>
<div class="empty">
    <?php if ($search !== '') : ?>
    <p class="empty__title"><?= $this->t('Nothing found') ?></p>
    <?php else : ?>
    <p class="empty__title"><?= $this->t('No files yet') ?></p>
    <?php endif; ?>
</div>
<?php else : ?>
<div class="media-grid">
    <?php foreach ($items as $item) :
        $url = $this->url(\Dotify\Lumos\Media\Media::urlPath($item));
        ?>
    <a class="media-tile" href="<?= $this->url('/admin/media/' . $item['id']) ?>">
        <?php if (str_starts_with($item['mime'], 'image/')) : ?>
        <img class="media-tile__thumb" src="<?= $url ?>"<?= $this->srcset($item['id'], '(min-width: 600px) 152px, 45vw') ?> alt="<?= $this->e($item['alt']) ?>" width="<?= $item['width'] ?>" height="<?= $item['height'] ?>" loading="lazy">
        <?php else : ?>
        <span class="media-tile__thumb cluster"><?= $this->icon('document', 'icon icon--lg') ?></span>
        <?php endif; ?>
        <span class="media-tile__name" title="<?= $this->e($item['filename']) ?>"><?= $this->e($item['filename']) ?></span>
        <span class="media-tile__meta"><?= $this->e($size($item['size'])) ?></span>
    </a>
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

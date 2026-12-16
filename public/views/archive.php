<?php

declare(strict_types=1);

/**
 * A category's or a tag's posts, newest first, a page at a time, at
 * /category/<slug> and /tag/<slug>; or a public content type's entries at
 * its address. Drawn inside the theme's layout; a theme replaces it by
 * shipping its own archive.php.
 *
 * @var \Dotify\Lumos\View $this
 * @var string $heading the term's name, or the type's plural
 * @var string|null $kind category or tag; null for a content type
 * @var string $address of the list's first page
 * @var list<array{title: string, path: string, published_at: string, excerpt: string,
 *                 image: array{src: string, width: int|null, height: int|null}|null}> $posts
 * @var int $page
 * @var bool $more
 */
$this->layout('layout', ['title' => $heading]);
?>
<section class="archive">
    <?php if ($kind !== null) : ?>
    <p class="archive__kind"><?= $kind === 'tag' ? $this->t('Tag') : $this->t('Category') ?></p>
    <?php endif; ?>
    <h1 class="archive__title"><?= $this->e($heading) ?></h1>
    <?= $this->insert('partials/post-cards', ['posts' => $posts, 'home' => (string) $this->get('home', '/'), 'lazy' => false]) ?>
    <?php if ($page > 1 || $more) : ?>
    <nav class="archive__pages" aria-label="<?= $this->t('Pages of the list') ?>">
        <?php if ($page > 1) : ?>
        <a href="<?= $this->url($address, $page > 2 ? ['page' => (string) ($page - 1)] : []) ?>" rel="prev"><?= $this->t('Newer') ?></a>
        <?php endif; ?>
        <?php if ($more) : ?>
        <a href="<?= $this->url($address, ['page' => (string) ($page + 1)]) ?>" rel="next"><?= $this->t('Older') ?></a>
        <?php endif; ?>
    </nav>
    <?php endif; ?>
</section>

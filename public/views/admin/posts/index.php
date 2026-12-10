<?php

declare(strict_types=1);

/**
 * The site's posts, newest first, a page at a time.
 *
 * @var \Dotify\Lumos\View $this
 * @var list<array{id: int, locale: string, title: string, status: string, author_id: int|null, author: string|null,
 *                 published_at: string|null, updated_at: string}> $posts
 * @var list<bool> $editable whether the signed-in user may change each one
 * @var int $page
 * @var bool $more
 * @var bool $languages
 * @var bool $canCreate
 * @var bool $canDesign
 */
$this->layout('admin/layout', ['title' => $this->translator()->t('Posts')]);
$now = gmdate('Y-m-d H:i:s');
?>
<header class="page__header">
    <h1 class="page__title"><?= $this->t('Posts') ?></h1>
    <div class="page__actions">
        <?php if ($canDesign) : ?>
        <a class="button button--secondary" href="<?= $this->url('/admin/posts/template') ?>"><?= $this->icon('paint-brush') ?> <?= $this->t('Post template') ?></a>
        <?php endif; ?>
        <?php if ($canCreate) : ?>
        <a class="button button--primary" href="<?= $this->url('/admin/posts/new') ?>"><?= $this->icon('plus') ?> <?= $this->t('New post') ?></a>
        <?php endif; ?>
    </div>
</header>
<?php if ($posts === []) : ?>
<div class="empty">
    <p class="empty__title"><?= $this->t('No posts yet') ?></p>
</div>
<?php else : ?>
<div class="table-wrap">
    <table class="table">
        <thead>
            <tr>
                <th scope="col"><?= $this->t('Title') ?></th>
                <th scope="col"><?= $this->t('Author') ?></th>
                <th scope="col"><?= $this->t('Status') ?></th>
                <th scope="col"><?= $this->t('Date') ?></th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($posts as $index => $post) : ?>
            <tr>
                <td>
                    <span class="cluster">
                        <?php if ($editable[$index] ?? false) : ?>
                        <a class="table__primary" href="<?= $this->url('/admin/posts/' . $post['id']) ?>"><?= $this->e($post['title']) ?></a>
                        <?php else : ?>
                        <span class="table__primary"><?= $this->e($post['title']) ?></span>
                        <?php endif; ?>
                        <?php if ($languages) : ?><span class="badge badge--neutral"><?= $this->e(strtoupper($post['locale'])) ?></span><?php endif; ?>
                    </span>
                </td>
                <td><?= $this->e($post['author'] ?? '') ?></td>
                <td>
                    <?php if ($post['status'] !== 'published') : ?>
                    <span class="badge badge--neutral"><?= $this->t('Draft') ?></span>
                    <?php elseif ($post['published_at'] !== null && $post['published_at'] > $now) : ?>
                    <span class="badge badge--info"><?= $this->t('Scheduled') ?></span>
                    <?php else : ?>
                    <span class="badge badge--success"><?= $this->t('Published') ?></span>
                    <?php endif; ?>
                </td>
                <td><?= $this->date($post['published_at'] ?? $post['updated_at']) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php if ($page > 1 || $more) : ?>
<nav class="cluster" aria-label="<?= $this->t('Pages of the list') ?>">
    <?php if ($page > 1) : ?>
    <a class="button button--ghost" href="<?= $this->url('/admin/posts', ['page' => $page - 1]) ?>"><?= $this->icon('chevron-left') ?> <?= $this->t('Newer') ?></a>
    <?php endif; ?>
    <?php if ($more) : ?>
    <a class="button button--ghost" href="<?= $this->url('/admin/posts', ['page' => $page + 1]) ?>"><?= $this->t('Older') ?> <?= $this->icon('chevron-right') ?></a>
    <?php endif; ?>
</nav>
<?php endif; ?>
<?php endif; ?>

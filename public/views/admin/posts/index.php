<?php

declare(strict_types=1);

/**
 * The site's posts, or an added type's entries, newest first, a page at a time.
 *
 * @var \Dotify\Lumos\View $this
 * @var string $base /admin/posts, or /admin/content/<key> for an added type
 * @var array{key: string, name: string, plural: string, base: string, public: bool}|null $kind the added type; null for posts
 * @var list<array{id: int, locale: string, title: string, status: string, author_id: int|null, author: string|null,
 *                 published_at: string|null, updated_at: string}> $posts
 * @var list<bool> $editable whether the signed-in user may change each one
 * @var int $page
 * @var bool $more
 * @var bool $languages
 * @var bool $canCreate
 * @var bool $canDesign
 * @var bool $canPublish
 * @var bool $canDelete
 * @var bool $canTerms may rename, merge and delete categories and tags
 */
$heading = $kind === null ? $this->translator()->t('Posts') : $kind['plural'];
$this->layout('admin/layout', ['title' => $heading]);
$now = gmdate('Y-m-d H:i:s');
$bulk = $canPublish || $canDelete;
?>
<header class="page__header">
    <h1 class="page__title"><?= $this->e($heading) ?></h1>
    <div class="page__actions">
        <?php if ($canTerms && $kind === null) : ?>
        <a class="button button--secondary" href="<?= $this->url('/admin/terms') ?>"><?= $this->icon('tag') ?> <?= $this->t('Categories and tags') ?></a>
        <?php endif; ?>
        <?php if ($canDesign && $kind === null) : ?>
        <a class="button button--secondary" href="<?= $this->url('/admin/posts/template') ?>"><?= $this->icon('paint-brush') ?> <?= $this->t('Post template') ?></a>
        <?php endif; ?>
        <?php if ($canCreate) : ?>
        <a class="button button--primary" href="<?= $this->url($base . '/new') ?>"><?= $this->icon('plus') ?> <?= $kind === null ? $this->t('New post') : $this->t('New entry') ?></a>
        <?php endif; ?>
    </div>
</header>
<?php if ($posts === []) : ?>
<div class="empty">
    <p class="empty__title"><?= $kind === null ? $this->t('No posts yet') : $this->t('No entries yet') ?></p>
</div>
<?php else : ?>
<?php if ($bulk) : ?>
<?= $this->insert('partials/bulk-bar', ['action' => $this->url($base . '/bulk'), 'canPublish' => $canPublish, 'canDelete' => $canDelete]) ?>
<?php endif; ?>
<div class="table-wrap">
    <table class="table">
        <thead>
            <tr>
                <?php if ($bulk) : ?><th scope="col" class="table__check"><input class="checkbox" type="checkbox" data-bulk-all aria-label="<?= $this->t('Select all') ?>"></th><?php endif; ?>
                <th scope="col"><?= $this->t('Title') ?></th>
                <th scope="col"><?= $this->t('Author') ?></th>
                <th scope="col"><?= $this->t('Status') ?></th>
                <th scope="col"><?= $this->t('Date') ?></th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($posts as $index => $post) : ?>
            <tr>
                <?php if ($bulk) : ?>
                <td class="table__check"><input class="checkbox" type="checkbox" name="ids[]" form="bulk-form" value="<?= $post['id'] ?>"<?= ($editable[$index] ?? false) ? '' : ' disabled' ?>
                    aria-label="<?= $this->t('Select “%s”', $post['title']) ?>"></td>
                <?php endif; ?>
                <td>
                    <span class="cluster">
                        <?php if ($editable[$index] ?? false) : ?>
                        <a class="table__primary" href="<?= $this->url($base . '/' . $post['id']) ?>"><?= $this->e($post['title']) ?></a>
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
                    <?php if ($post['pending']) : ?>
                    <span class="badge badge--warning"><?= $this->t('Awaiting review') ?></span>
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
    <a class="button button--ghost" href="<?= $this->url($base, ['page' => $page - 1]) ?>"><?= $this->icon('chevron-left') ?> <?= $this->t('Newer') ?></a>
    <?php endif; ?>
    <?php if ($more) : ?>
    <a class="button button--ghost" href="<?= $this->url($base, ['page' => $page + 1]) ?>"><?= $this->t('Older') ?> <?= $this->icon('chevron-right') ?></a>
    <?php endif; ?>
</nav>
<?php endif; ?>
<?php endif; ?>

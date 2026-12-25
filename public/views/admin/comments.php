<?php

declare(strict_types=1);

/**
 * Comments waiting for approval, or those approved, newest first.
 *
 * @var \Dotify\Lumos\View $this
 * @var string $status pending or approved
 * @var int $page
 * @var array{items: list<array{id: int, content_id: int, name: string, email: string, body: string, status: string,
 *                              created_at: string, title: string}>, more: bool} $list
 * @var int $waiting
 * @var bool $enabled the site takes comments
 */
$this->layout('admin/layout', ['title' => $this->translator()->t('Comments')]);
$query = static fn (array $more): array => ($status === 'approved' ? ['status' => 'approved'] : []) + $more;
?>
<header class="page__header">
    <div>
        <h1 class="page__title"><?= $this->t('Comments') ?></h1>
    </div>
</header>
<div class="page__body stack">
    <?php if (!$enabled) : ?>
    <div class="alert alert--warning" role="status"><?= $this->icon('exclamation-triangle') ?><div><p class="alert__text">
        <?= $this->t('Comments are off for the site.') ?> <a href="<?= $this->url('/admin/settings') ?>"><?= $this->t('Settings') ?></a></p></div></div>
    <?php endif; ?>
    <nav class="tabs" aria-label="<?= $this->t('Comments') ?>">
        <a class="tabs__tab" href="<?= $this->url('/admin/comments') ?>"<?= $status === 'pending' ? ' aria-current="page"' : '' ?>>
            <?= $this->t('Awaiting approval') ?><?= $waiting > 0 ? ' (' . $waiting . ')' : '' ?></a>
        <a class="tabs__tab" href="<?= $this->url('/admin/comments', ['status' => 'approved']) ?>"<?= $status === 'approved' ? ' aria-current="page"' : '' ?>>
            <?= $this->t('Approved') ?></a>
    </nav>
    <?php if ($list['items'] === []) : ?>
    <div class="empty">
        <p class="empty__title"><?= $status === 'pending' ? $this->t('Nothing waits for approval') : $this->t('No approved comments yet') ?></p>
    </div>
    <?php else : ?>
    <div class="table-wrap">
        <table class="table table--cards">
            <thead>
                <tr>
                    <th scope="col"><?= $this->t('Comment') ?></th>
                    <th scope="col"><?= $this->t('Post') ?></th>
                    <th scope="col"><?= $this->t('Date') ?></th>
                    <th scope="col"><span class="visually-hidden"><?= $this->t('Actions') ?></span></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($list['items'] as $comment) : ?>
                <tr>
                    <td>
                        <span class="table__primary"><?= $this->e($comment['name']) ?></span>
                        <?php if ($comment['email'] !== '') : ?><span class="text-sm muted"><?= $this->e($comment['email']) ?></span><?php endif; ?>
                        <p class="text-sm"><?= nl2br($this->e(mb_strimwidth($comment['body'], 0, 400, '…')), false) ?></p>
                    </td>
                    <td><a href="<?= $this->url('/admin/posts/' . $comment['content_id']) ?>"><?= $this->e($comment['title']) ?></a></td>
                    <td><?= $this->date($comment['created_at']) ?></td>
                    <td>
                        <div class="cluster">
                            <?php if ($comment['status'] === 'pending') : ?>
                            <form method="post" action="<?= $this->url('/admin/comments/' . $comment['id'] . '/approve') ?>">
                                <?= $this->insert('partials/csrf') ?>
                                <button class="button button--primary button--small" type="submit"><?= $this->t('Approve') ?></button>
                            </form>
                            <?php endif; ?>
                            <form method="post" action="<?= $this->url('/admin/comments/' . $comment['id'] . '/delete') ?>"
                                data-confirm="<?= $this->t('Delete this comment? This cannot be undone.') ?>">
                                <?= $this->insert('partials/csrf') ?>
                                <input type="hidden" name="status" value="<?= $this->e($status) ?>">
                                <button class="button button--ghost button--small button--icon" type="submit" aria-label="<?= $this->t('Delete') ?>"
                                    title="<?= $this->t('Delete') ?>"><?= $this->icon('trash') ?></button>
                            </form>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
    <?php if ($page > 1 || $list['more']) : ?>
    <nav class="cluster" aria-label="<?= $this->t('Pages of the list') ?>">
        <?php if ($page > 1) : ?>
        <a class="button button--ghost" href="<?= $this->url('/admin/comments', $query(['page' => $page - 1])) ?>"><?= $this->icon('chevron-left') ?> <?= $this->t('Newer') ?></a>
        <?php endif; ?>
        <?php if ($list['more']) : ?>
        <a class="button button--ghost" href="<?= $this->url('/admin/comments', $query(['page' => $page + 1])) ?>"><?= $this->t('Older') ?> <?= $this->icon('chevron-right') ?></a>
        <?php endif; ?>
    </nav>
    <?php endif; ?>
</div>

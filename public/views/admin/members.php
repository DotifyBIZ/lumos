<?php

declare(strict_types=1);

/**
 * Visitors' accounts on the site, newest first, and whether visitors may register (MembersController).
 *
 * @var \Dotify\Lumos\View $this
 * @var list<array{id: int, email: string, name: string, confirmed_at: string|null, created_at: string,
 *                 last_login_at: string|null}> $members
 * @var bool $open
 */
$this->layout('admin/layout', ['title' => $this->translator()->t('Visitor accounts')]);
?>
<header class="page__header">
    <div>
        <h1 class="page__title"><?= $this->t('Visitor accounts') ?></h1>
    </div>
</header>
<div class="page__body stack">
    <section class="card">
    <form class="card__body form" method="post" action="<?= $this->url('/admin/members') ?>">
        <?= $this->insert('partials/csrf') ?>
        <input type="hidden" name="open" value="">
        <label class="check" title="<?= $this->t('Each confirms their address by a link') ?>">
            <input class="switch" type="checkbox" name="open" value="1"<?= $open ? ' checked' : '' ?>>
            <span><?= $this->t('Visitors may register') ?></span>
        </label>
        <div class="cluster">
            <button class="button button--primary" type="submit"><?= $this->t('Save') ?></button>
        </div>
    </form>
    </section>
    <?php if ($members === []) : ?>
    <div class="empty">
        <p class="empty__title"><?= $this->t('No visitor accounts yet') ?></p>
    </div>
    <?php else : ?>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr>
                    <th scope="col"><?= $this->t('Name') ?></th>
                    <th scope="col"><?= $this->t('Email') ?></th>
                    <th scope="col"><?= $this->t('Registered') ?></th>
                    <th scope="col"><?= $this->t('Last sign-in') ?></th>
                    <th scope="col"><span class="visually-hidden"><?= $this->t('Actions') ?></span></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($members as $member) : ?>
                <tr>
                    <td>
                        <span class="table__primary"><?= $this->e($member['name']) ?></span>
                        <?php if ($member['confirmed_at'] === null) : ?>
                        <span class="badge badge--neutral"><?= $this->t('Not confirmed') ?></span>
                        <?php endif; ?>
                    </td>
                    <td><?= $this->e($member['email']) ?></td>
                    <td><?= $this->date($member['created_at']) ?></td>
                    <td><?= $member['last_login_at'] === null ? $this->t('Never') : $this->date($member['last_login_at']) ?></td>
                    <td>
                        <form method="post" action="<?= $this->url('/admin/members/' . $member['id'] . '/delete') ?>"
                            data-confirm="<?= $this->t('Delete this account? It cannot be undone.') ?>">
                            <?= $this->insert('partials/csrf') ?>
                            <button class="button button--ghost button--small" type="submit"><?= $this->t('Delete') ?></button>
                        </form>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</div>

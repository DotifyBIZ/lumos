<?php

declare(strict_types=1);

/**
 * @var \Dotify\Lumos\View $this
 * @var list<\Dotify\Lumos\Auth\User> $users
 * @var list<bool> $secured whether each user has a second step at sign-in
 * @var list<bool> $manageable whether the signed-in user may change each one
 */
$this->layout('admin/layout', ['title' => $this->translator()->t('Users')]);
?>
<header class="page__header">
    <div>
        <h1 class="page__title"><?= $this->t('Users') ?></h1>
        <p class="page__subtitle"><?= $this->t('Everyone who can sign in to this admin, and what their role lets them do.') ?></p>
    </div>
    <div class="page__actions">
        <a class="button button--primary" href="<?= $this->url('/admin/users/new') ?>"><?= $this->icon('plus') ?> <?= $this->t('Invite someone') ?></a>
    </div>
</header>
<div class="table-wrap">
    <table class="table">
        <thead>
            <tr>
                <th scope="col"><?= $this->t('Name') ?></th>
                <th scope="col"><?= $this->t('Role') ?></th>
                <th scope="col"><?= $this->t('Sign-in protection') ?></th>
                <th scope="col"><?= $this->t('Last sign-in') ?></th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($users as $index => $user) : ?>
            <tr>
                <td>
                    <div class="cluster">
                        <span class="avatar avatar--sm" aria-hidden="true"><?= $this->e($user->initials()) ?></span>
                        <span class="stack stack--sm">
                            <?php if ($manageable[$index] ?? false) : ?>
                            <a class="table__primary" href="<?= $this->url('/admin/users/' . $user->id) ?>"><?= $this->e($user->name) ?></a>
                            <?php else : ?>
                            <span class="table__primary"><?= $this->e($user->name) ?></span>
                            <?php endif; ?>
                            <span class="text-sm muted"><?= $this->e($user->email) ?></span>
                        </span>
                    </div>
                </td>
                <td>
                    <?= $this->t($user->roleName) ?>
                    <?php if (!$user->isActive()) : ?><span class="badge badge--neutral"><?= $this->t('Disabled') ?></span><?php endif; ?>
                    <?php if ($user->passwordHash === null) : ?><span class="badge badge--info"><?= $this->t('Invited') ?></span><?php endif; ?>
                </td>
                <td>
                    <?php if ($secured[$index] ?? false) : ?>
                    <span class="badge badge--success"><?= $this->icon('shield-check', 'icon icon--sm') ?> <?= $this->t('On') ?></span>
                    <?php else : ?>
                    <span class="badge badge--warning"><?= $this->t('Password only') ?></span>
                    <?php endif; ?>
                </td>
                <td><?= $user->lastLoginAt === null ? $this->t('Never') : $this->date($user->lastLoginAt) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</div>

<?php

declare(strict_types=1);

/**
 * @var \Dotify\Lumos\View $this
 * @var bool $secured whether the user has a second step at sign-in
 * @var bool $databaseFailed whether a database change failed, shown to owners
 */
/** @var \Dotify\Lumos\App $app */
$app = $this->get('app');
$user = $app->auth()->user();
$this->layout('admin/layout', ['title' => $this->translator()->t('Dashboard')]);
$t = $this->translator();
$links = [
    ['/admin/pages', 'document-text', $t->t('Pages'), 'content.view'],
    ['/admin/media', 'photo', $t->t('Media'), 'media.upload'],
    ['/admin/menus', 'queue-list', $t->t('Menus'), 'menus.manage'],
    ['/admin/users', 'users', $t->t('Users'), 'users.manage'],
    ['/admin/roles', 'key', $t->t('Roles'), 'roles.manage'],
    ['/admin/activity', 'clock', $t->t('Activity'), 'audit.view'],
    ['/admin/account', 'user-circle', $t->t('Your account'), null],
];
?>
<header class="page__header">
    <div>
        <h1 class="page__title"><?= $this->t('Hello, %s', $user?->name ?? '') ?></h1>
    </div>
</header>
<div class="page__body">
    <?php if ($databaseFailed) : ?>
    <div class="alert alert--danger" role="alert">
        <?= $this->icon('exclamation-triangle') ?>
        <div>
            <p class="alert__title"><?= $this->t('A database change failed.') ?></p>
            <p class="alert__text"><?= $this->t('Lumos tries it again on its own.') ?></p>
        </div>
        <a class="button button--secondary button--small" href="<?= $this->url('/admin/update') ?>"><?= $this->t('Details') ?></a>
    </div>
    <?php endif; ?>
    <?php if (!$secured) : ?>
    <div class="alert alert--warning" role="status">
        <?= $this->icon('shield-check') ?>
        <div>
            <p class="alert__title"><?= $this->t('Protect your account') ?></p>
            <p class="alert__text"><?= $this->t('Add a passkey or an authenticator app, so a password alone cannot open your account.') ?></p>
        </div>
        <a class="button button--secondary button--small" href="<?= $this->url('/admin/account') ?>"><?= $this->t('Set it up') ?></a>
    </div>
    <?php endif; ?>
    <div class="grid grid--2">
        <?php foreach ($links as [$href, $icon, $label, $permission]) :
            if ($permission !== null && !$user?->can($permission)) {
                continue;
            }
            ?>
        <a class="card card--interactive card__body cluster" href="<?= $this->url($href) ?>">
            <?= $this->icon($icon, 'icon icon--lg') ?>
            <span class="card__title"><?= $this->e($label) ?></span>
        </a>
        <?php endforeach; ?>
    </div>
</div>

<?php

declare(strict_types=1);

/**
 * @var \Dotify\Lumos\View $this
 * @var bool $secured whether the user has a second step at sign-in
 */
/** @var \Dotify\Lumos\App $app */
$app = $this->get('app');
$user = $app->auth()->user();
$this->layout('admin/layout', ['title' => $this->translator()->t('Dashboard')]);
$links = [
    ['/admin/account', 'user-circle', $this->translator()->t('Your account'), $this->translator()->t('Your name, password, passkeys and sign-ins.'), null],
    ['/admin/users', 'users', $this->translator()->t('Users'), $this->translator()->t('Invite people and choose what they can do.'), 'users.manage'],
    ['/admin/roles', 'key', $this->translator()->t('Roles'), $this->translator()->t('Decide what each role may do.'), 'roles.manage'],
    ['/admin/activity', 'clock', $this->translator()->t('Activity'), $this->translator()->t('Who changed what, and when.'), 'audit.view'],
];
?>
<header class="page__header">
    <div>
        <h1 class="page__title"><?= $this->t('Hello, %s', $user?->name ?? '') ?></h1>
        <p class="page__subtitle"><?= $this->t('Everything for your site starts here.') ?></p>
    </div>
</header>
<div class="page__body">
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
        <?php foreach ($links as [$href, $icon, $label, $text, $permission]) :
            if ($permission !== null && !$user?->can($permission)) {
                continue;
            }
            ?>
        <a class="card card--interactive card__body cluster" href="<?= $this->url($href) ?>">
            <?= $this->icon($icon, 'icon icon--lg') ?>
            <span class="stack stack--sm">
                <span class="card__title"><?= $this->e($label) ?></span>
                <span class="muted"><?= $this->e($text) ?></span>
            </span>
        </a>
        <?php endforeach; ?>
    </div>
</div>

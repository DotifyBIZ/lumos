<?php

declare(strict_types=1);

/**
 * The link that lets a user choose a password.
 *
 * @var \Dotify\Lumos\View $this
 * @var \Dotify\Lumos\Auth\User $target
 * @var string $link absolute URL
 * @var bool $new whether the user was just invited
 */
$this->layout('admin/layout', ['title' => $this->translator()->t('Sign-in link')]);
?>
<header class="page__header">
    <div>
        <p class="text-sm"><a href="<?= $this->url('/admin/users') ?>"><?= $this->icon('arrow-left', 'icon icon--sm') ?> <?= $this->t('Users') ?></a></p>
        <h1 class="page__title"><?= $new ? $this->t('%s is invited', $target->name) : $this->t('A new link for %s', $target->name) ?></h1>
        <p class="page__subtitle"><?= $this->t('Send this link to %s yourself, by email or chat. With it they choose a password and sign in.', $target->email) ?></p>
    </div>
</header>
<section class="card">
    <div class="card__body stack">
        <div class="input-group">
            <input class="input mono" id="invite-link" value="<?= $this->e($link) ?>" readonly aria-label="<?= $this->t('Sign-in link') ?>">
            <button class="button button--primary" type="button" data-copy="invite-link" data-copied="<?= $this->t('Copied') ?>">
                <?= $this->icon('clipboard', 'icon icon--sm') ?> <?= $this->t('Copy') ?>
            </button>
        </div>
        <p class="text-sm muted"><?= $this->t('The link works once and for 7 days. Anyone who has it can set the password, so send it only to them.') ?></p>
    </div>
    <div class="card__footer">
        <a class="button button--ghost" href="<?= $this->url('/admin/users') ?>"><?= $this->t('Done') ?></a>
    </div>
</section>

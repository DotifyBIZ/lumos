<?php

declare(strict_types=1);

/**
 * New recovery codes, shown once.
 *
 * @var \Dotify\Lumos\View $this
 * @var list<string> $codes
 * @var bool $first whether they come with the first second step
 */
$this->layout('admin/layout', ['title' => $this->translator()->t('Recovery codes')]);
?>
<header class="page__header">
    <div>
        <h1 class="page__title"><?= $this->t('Save your recovery codes') ?></h1>
        <p class="page__subtitle">
            <?= $first
                ? $this->t('Your sign-in is protected. If you ever lose your phone and passkeys, one of these codes lets you in.')
                : $this->t('These replace your old codes, which no longer work.') ?>
        </p>
    </div>
</header>
<div class="page__body">
    <section class="card">
        <div class="card__body stack">
            <div class="alert alert--warning" role="status">
                <?= $this->icon('exclamation-triangle') ?>
                <div><p class="alert__text"><?= $this->t('This is the only time they are shown. Keep them in a password manager or print them, and keep them away from this computer.') ?></p></div>
            </div>
            <textarea class="textarea mono" id="recovery-codes" rows="<?= count($codes) ?>" readonly aria-label="<?= $this->t('Recovery codes') ?>"><?= $this->e(implode("\n", $codes)) ?></textarea>
            <p class="text-sm muted"><?= $this->t('Each code works once.') ?></p>
        </div>
        <div class="card__footer">
            <button class="button button--secondary" type="button" data-copy="recovery-codes" data-copied="<?= $this->t('Copied') ?>">
                <?= $this->icon('clipboard', 'icon icon--sm') ?> <?= $this->t('Copy') ?>
            </button>
            <a class="button button--primary" href="<?= $this->url('/admin/account') ?>"><?= $this->t('I have saved them') ?></a>
        </div>
    </section>
</div>

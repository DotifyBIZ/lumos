<?php

declare(strict_types=1);

/**
 * Nox (NoxController): the key this site shares with Nox, shown once when it is made.
 *
 * @var \Dotify\Lumos\View $this
 * @var bool $connected
 * @var string $since when the key was made, UTC
 * @var string|null $key the new key, only right after it was made
 * @var string $address where Nox reaches the site
 */
$this->layout('admin/layout', ['title' => $this->translator()->t('Nox')]);
?>
<header class="page__header">
    <div>
        <h1 class="page__title"><?= $this->t('Nox') ?></h1>
    </div>
    <span class="badge <?= $connected ? 'badge--success' : 'badge--neutral' ?>"><?= $connected ? $this->t('Connected') : $this->t('Not connected') ?></span>
</header>
<div class="page__body stack">
    <?php if ($key !== null) : ?>
    <section class="card">
        <div class="card__body stack">
            <div class="alert alert--warning" role="status">
                <?= $this->icon('exclamation-triangle') ?>
                <div><p class="alert__text"><?= $this->t('Paste the key into Nox now. This is the only time it is shown.') ?></p></div>
            </div>
            <div class="field">
                <label class="field__label" for="nox-address"><?= $this->t('Address') ?></label>
                <input class="input mono" id="nox-address" value="<?= $this->e($address) ?>" readonly>
            </div>
            <div class="field">
                <label class="field__label" for="nox-key"><?= $this->t('Key') ?></label>
                <div class="input-group">
                    <input class="input mono" id="nox-key" value="<?= $this->e($key) ?>" readonly>
                    <button class="button" type="button" data-copy="nox-key" data-copied="<?= $this->t('Copied') ?>">
                        <?= $this->icon('clipboard', 'icon icon--sm') ?> <?= $this->t('Copy') ?>
                    </button>
                </div>
            </div>
        </div>
    </section>
    <?php endif; ?>
    <section class="card">
        <div class="card__body stack">
            <?php if ($connected && $since !== '') : ?>
            <p><?= $this->t('Connected since %s', $this->date($since, 'j.m.Y H:i')) ?></p>
            <?php endif; ?>
            <div class="cluster">
                <form method="post" action="<?= $this->url('/admin/nox') ?>"
                    <?= $connected ? 'data-confirm="' . $this->t('Make a new key? Nox stops working until it has the new one.') . '"' : '' ?>>
                    <?= $this->insert('partials/csrf') ?>
                    <button class="button button--primary" type="submit"><?= $this->icon('key', 'icon icon--sm') ?> <?= $connected ? $this->t('New key') : $this->t('Connect') ?></button>
                </form>
                <?php if ($connected) : ?>
                <form method="post" action="<?= $this->url('/admin/nox/disconnect') ?>" data-confirm="<?= $this->t('Disconnect Nox? It can no longer reach this site.') ?>">
                    <?= $this->insert('partials/csrf') ?>
                    <button class="button button--danger" type="submit"><?= $this->t('Disconnect') ?></button>
                </form>
                <?php endif; ?>
            </div>
        </div>
    </section>
</div>

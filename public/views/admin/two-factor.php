<?php

declare(strict_types=1);

/**
 * Setting up an authenticator app: the key to add, then a code to prove it works.
 *
 * @var \Dotify\Lumos\View $this
 * @var string $secret base32
 * @var string $uri otpauth://
 * @var string|null $error already translated
 */
$this->layout('admin/layout', ['title' => $this->translator()->t('Set up an authenticator app')]);
?>
<header class="page__header">
    <div>
        <h1 class="page__title"><?= $this->t('Set up an authenticator app') ?></h1>
        <p class="page__subtitle"><?= $this->t('Any authenticator app works, such as Microsoft Authenticator, Google Authenticator or 1Password.') ?></p>
    </div>
</header>
<div class="page__body">
    <section class="card" aria-labelledby="key-title">
        <div class="card__header"><h2 class="card__title" id="key-title"><?= $this->t('1. Add this key to the app') ?></h2></div>
        <div class="card__body stack">
            <p class="muted"><?= $this->t('In the app, add an account and enter the key by hand. If you are on your phone, the button below opens the app.') ?></p>
            <div class="input-group">
                <input class="input mono" id="totp-secret" value="<?= $this->e(trim(chunk_split($secret, 4, ' '))) ?>" readonly aria-label="<?= $this->t('Key') ?>">
                <button class="button button--secondary" type="button" data-copy="totp-secret" data-copied="<?= $this->t('Copied') ?>">
                    <?= $this->icon('clipboard', 'icon icon--sm') ?> <?= $this->t('Copy') ?>
                </button>
            </div>
            <p><a class="button button--ghost" href="<?= $this->e($uri) ?>"><?= $this->icon('device-phone-mobile', 'icon icon--sm') ?> <?= $this->t('Open in the authenticator app') ?></a></p>
        </div>
    </section>
    <section class="card" aria-labelledby="code-title">
        <div class="card__header"><h2 class="card__title" id="code-title"><?= $this->t('2. Enter the code the app shows') ?></h2></div>
        <form class="card__body form" method="post" action="<?= $this->url('/admin/account/two-factor') ?>">
            <?= $this->insert('partials/csrf') ?>
            <div class="field">
                <label class="field__label" for="code"><?= $this->t('6-digit code') ?></label>
                <input class="input otp-input" id="code" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]{6,7}" maxlength="7" required
                    <?= $error !== null ? 'aria-invalid="true" aria-describedby="code-error"' : '' ?>>
                <?= $this->insert('partials/error', ['message' => $error, 'id' => 'code-error']) ?>
            </div>
            <div class="form-actions">
                <button class="button button--primary" type="submit"><?= $this->t('Turn on') ?></button>
                <a class="button button--ghost" href="<?= $this->url('/admin/account') ?>"><?= $this->t('Cancel') ?></a>
            </div>
        </form>
    </section>
</div>

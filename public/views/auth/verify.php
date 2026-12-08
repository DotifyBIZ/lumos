<?php

declare(strict_types=1);

/**
 * The second step of signing in.
 *
 * @var \Dotify\Lumos\View $this
 * @var string|null $error already translated
 * @var bool $hasTotp
 * @var bool $hasPasskeys
 */
$this->layout('auth/layout', ['title' => $this->translator()->t('Confirm it is you')]);
?>
<section class="auth__card" aria-labelledby="verify-title">
    <div class="stack stack--sm">
        <h1 class="auth__title" id="verify-title"><?= $this->t('One more step') ?></h1>
        <p class="auth__text"><?= $this->t('Your account has two-step sign-in. Confirm it is you.') ?></p>
    </div>
    <?php if ($error !== null) : ?>
    <div class="alert alert--danger" role="alert"><?= $this->icon('x-circle') ?><div><p class="alert__text"><?= $this->e($error) ?></p></div></div>
    <?php endif; ?>
    <?php if ($hasPasskeys) : ?>
    <button class="passkey-button" type="button" hidden
        data-passkey="get"
        data-options="<?= $this->url('/admin/login/passkey/options') ?>"
        data-verify="<?= $this->url('/admin/login/passkey') ?>"
        data-error="passkey-error"
        data-cancelled="<?= $this->t('Using the passkey was cancelled.') ?>">
        <?= $this->icon('finger-print') ?> <?= $this->t('Use your passkey') ?>
    </button>
    <p class="field__error" id="passkey-error" role="alert" hidden></p>
    <?php endif; ?>
    <?php if ($hasTotp) : ?>
    <form class="form" method="post" action="<?= $this->url('/admin/login/verify') ?>">
        <?= $this->insert('partials/csrf') ?>
        <div class="field">
            <label class="field__label" for="code"><?= $this->t('Code from your authenticator app') ?></label>
            <input class="otp-input" id="code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9 ]{6,7}" maxlength="7" required>
        </div>
        <button class="button button--primary button--block" type="submit"><?= $this->t('Continue') ?></button>
    </form>
    <?php endif; ?>
    <details class="stack stack--sm">
        <summary class="text-sm"><?= $this->t('Use a recovery code') ?></summary>
        <form class="form" method="post" action="<?= $this->url('/admin/login/verify') ?>">
            <?= $this->insert('partials/csrf') ?>
            <div class="field">
                <label class="field__label" for="recovery"><?= $this->t('Recovery code') ?></label>
                <input class="input mono" id="recovery" name="code" type="text" autocomplete="off" spellcheck="false" required>
            </div>
            <button class="button button--secondary button--block" type="submit"><?= $this->t('Continue') ?></button>
        </form>
    </details>
</section>

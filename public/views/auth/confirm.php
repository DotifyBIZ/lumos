<?php

declare(strict_types=1);

/**
 * "Confirm it is you" before a sensitive change.
 *
 * @var \Dotify\Lumos\View $this
 * @var string|null $error already translated
 * @var bool $hasPassword
 * @var bool $hasTotp
 * @var bool $hasPasskeys
 */
$this->layout('auth/layout', ['title' => $this->translator()->t('Confirm it is you')]);
?>
<section class="auth__card" aria-labelledby="confirm-title">
    <div class="stack stack--sm">
        <h1 class="auth__title" id="confirm-title"><?= $this->t('Confirm it is you') ?></h1>
        <p class="auth__text"><?= $this->t('This change needs a fresh confirmation. You will not be asked again for 15 minutes.') ?></p>
    </div>
    <?php if ($error !== null) : ?>
    <div class="alert alert--danger" role="alert"><?= $this->icon('x-circle') ?><div><p class="alert__text"><?= $this->e($error) ?></p></div></div>
    <?php endif; ?>
    <?php if ($hasPasskeys) : ?>
    <button class="passkey-button" type="button" hidden
        data-passkey="get"
        data-options="<?= $this->url('/admin/confirm/passkey/options') ?>"
        data-verify="<?= $this->url('/admin/confirm/passkey') ?>"
        data-error="passkey-error"
        data-cancelled="<?= $this->t('Using the passkey was cancelled.') ?>">
        <?= $this->icon('finger-print') ?> <?= $this->t('Use your passkey') ?>
    </button>
    <p class="field__error" id="passkey-error" role="alert" hidden></p>
    <?php endif; ?>
    <form class="form" method="post" action="<?= $this->url('/admin/confirm') ?>">
        <?= $this->insert('partials/csrf') ?>
        <?php if ($hasPassword) : ?>
        <div class="field">
            <label class="field__label" for="password"><?= $this->t('Password') ?></label>
            <input class="input" id="password" name="password" type="password" autocomplete="current-password">
        </div>
        <?php endif; ?>
        <?php if ($hasTotp) : ?>
        <div class="field">
            <label class="field__label" for="code"><?= $hasPassword ? $this->t('Or a code from your authenticator app') : $this->t('Code from your authenticator app') ?></label>
            <input class="otp-input" id="code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="7">
        </div>
        <?php endif; ?>
        <button class="button button--primary button--block" type="submit"><?= $this->t('Confirm') ?></button>
        <a class="text-sm" href="<?= $this->url('/admin') ?>"><?= $this->t('Cancel') ?></a>
    </form>
</section>

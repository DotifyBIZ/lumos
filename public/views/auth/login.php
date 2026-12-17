<?php

declare(strict_types=1);

/**
 * @var \Dotify\Lumos\View $this
 * @var string $email
 * @var string|null $error already translated
 */
$this->layout('auth/layout', ['title' => $this->translator()->t('Sign in')]);
// Other ways in that modules add, such as Microsoft: [label, path, icon].
$providers = $this->get('app')->events->filter('login.providers', []);
?>
<section class="auth__card" aria-labelledby="sign-in-title">
    <div class="stack stack--sm">
        <h1 class="auth__title" id="sign-in-title"><?= $this->t('Sign in') ?></h1>
    </div>
    <?php if ($error !== null) : ?>
    <div class="alert alert--danger" role="alert"><?= $this->icon('x-circle') ?><div><p class="alert__text"><?= $this->e($error) ?></p></div></div>
    <?php endif; ?>
    <button class="passkey-button" type="button" hidden
        data-passkey="get"
        data-options="<?= $this->url('/admin/login/passkey/options') ?>"
        data-verify="<?= $this->url('/admin/login/passkey') ?>"
        data-error="passkey-error"
        data-cancelled="<?= $this->t('Signing in with a passkey was cancelled.') ?>">
        <?= $this->icon('finger-print') ?> <?= $this->t('Sign in with a passkey') ?>
    </button>
    <p class="field__error" id="passkey-error" role="alert" hidden></p>
    <?php foreach (is_array($providers) ? $providers : [] as $provider) : ?>
        <?php if (is_array($provider) && is_string($provider['label'] ?? null) && is_string($provider['path'] ?? null)) : ?>
    <a class="button button--secondary button--block" href="<?= $this->url($provider['path']) ?>"><?=
        $this->icon(is_string($provider['icon'] ?? null) ? $provider['icon'] : 'key') ?> <?= $this->e($provider['label']) ?></a>
        <?php endif; ?>
    <?php endforeach; ?>
    <div class="auth__divider" role="separator"<?= is_array($providers) && $providers !== [] ? '' : ' data-passkey-only hidden' ?>><?=
        $this->t('or use your email') ?></div>
    <form class="form" method="post" action="<?= $this->url('/admin/login') ?>">
        <?= $this->insert('partials/csrf') ?>
        <div class="field">
            <label class="field__label" for="email"><?= $this->t('Email') ?></label>
            <input class="input" id="email" name="email" type="email" autocomplete="username webauthn" required value="<?= $this->e($email) ?>">
        </div>
        <div class="field">
            <label class="field__label" for="password"><?= $this->t('Password') ?></label>
            <input class="input" id="password" name="password" type="password" autocomplete="current-password" required>
        </div>
        <button class="button button--primary button--block" type="submit"><?= $this->t('Sign in') ?></button>
        <p class="text-sm muted"><?= $this->t('Forgot your password? Ask an administrator for a new sign-in link.') ?></p>
    </form>
</section>

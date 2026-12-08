<?php

declare(strict_types=1);

/**
 * Setting a password from a link an administrator shared.
 *
 * @var \Dotify\Lumos\View $this
 * @var \Dotify\Lumos\Auth\User $user
 * @var string|null $error already translated
 */
$this->layout('auth/layout', ['title' => $this->translator()->t('Set your password')]);
?>
<section class="auth__card" aria-labelledby="password-title">
    <div class="stack stack--sm">
        <h1 class="auth__title" id="password-title"><?= $this->t('Set your password') ?></h1>
        <p class="auth__text"><?= $this->t('Hello %s. Choose the password you will sign in with.', $user->name) ?></p>
    </div>
    <form class="form" method="post">
        <?= $this->insert('partials/csrf') ?>
        <input type="text" name="email" value="<?= $this->e($user->email) ?>" autocomplete="username" hidden>
        <div class="field">
            <label class="field__label" for="password"><?= $this->t('New password') ?></label>
            <input class="input" id="password" name="password" type="password" autocomplete="new-password" minlength="12" required
                <?= $error !== null ? 'aria-invalid="true" aria-describedby="password-error"' : 'aria-describedby="password-hint"' ?>>
            <span class="field__hint" id="password-hint"><?= $this->t('At least 12 characters. A few unrelated words are easy to remember and hard to guess.') ?></span>
            <?= $this->insert('partials/error', ['message' => $error, 'id' => 'password-error']) ?>
        </div>
        <button class="button button--primary button--block" type="submit"><?= $this->t('Save password') ?></button>
    </form>
</section>

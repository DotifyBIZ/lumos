<?php

declare(strict_types=1);

/**
 * A visitor's own account (AccountController): sign in, register, ask for a new password, set it, change the
 * account, or a notice. Drawn inside the theme's layout with the form block's look; a theme replaces it by shipping
 * its own account.php.
 *
 * @var \Dotify\Lumos\View $this
 * @var string $screen sign-in, register, forgot, reset, profile or notice
 * @var array<string, string> $errors field => message, already translated
 * @var array{email?: string, name?: string} $old
 * @var string|null $notice already translated
 * @var string $back where signing in leads
 * @var string $email
 * @var string $token the link's token, on reset
 * @var bool $open visitors may register
 * @var array{email: string, name: string}|null $member on profile
 */
$said = $this->translator();
$titles = [
    'sign-in' => $said->t('Sign in'),
    'register' => $said->t('Create an account'),
    'forgot' => $said->t('Forgot your password?'),
    'reset' => $said->t('Set a new password'),
    'profile' => $said->t('Your account'),
    'notice' => $said->t('Your account'),
];
$this->layout('layout', ['title' => $titles[$screen] ?? $titles['notice']]);
// One field: its label, its input and its error, which the input points to.
$field = function (string $name, string $label, string $type, string $autocomplete, string $value = '', bool $required = true) use ($errors): string {
    $error = $errors[$name] ?? null;
    $html = '<div class="l-form__field"><label class="l-form__label" for="account-' . $name . '">' . $this->e($label) . '</label>'
        . '<input class="l-form__input" id="account-' . $name . '" name="' . $name . '" type="' . $type . '" autocomplete="' . $autocomplete . '"'
        . ($type === 'password' ? '' : ' value="' . $this->e($value) . '"') . ($required ? ' required' : '')
        . ($error === null ? '' : ' aria-invalid="true" aria-describedby="account-' . $name . '-error"') . '>';
    if ($error !== null) {
        $html .= '<p class="l-form__message" id="account-' . $name . '-error" role="alert">' . $this->e($error) . '</p>';
    }

    return $html . '</div>';
};
$trap = '<p class="l-form__trap" aria-hidden="true"><label>Website <input name="website" tabindex="-1" autocomplete="off"></label></p>';
$button = fn (string $text): string => '<div class="l-form__field"><button class="l-form__button" type="submit">' . $this->e($text) . '</button></div>';
?>
<section class="archive account">
    <h1 class="archive__title"><?= $this->e($titles[$screen] ?? $titles['notice']) ?></h1>
    <?php if ($notice !== null) : ?>
    <p class="l-form__message" role="status"><?= $this->e($notice) ?></p>
    <?php endif; ?>

    <?php if ($screen === 'sign-in') : ?>
    <form class="l-form__form" method="post" action="<?= $this->url('/account/sign-in') ?>">
        <?= $this->insert('partials/csrf') ?>
        <input type="hidden" name="back" value="<?= $this->e($back) ?>">
        <?= $field('email', $said->t('Email'), 'email', 'username', $email) ?>
        <?= $field('password', $said->t('Password'), 'password', 'current-password') ?>
        <?= $button($said->t('Sign in')) ?>
    </form>
    <p><a href="<?= $this->url('/account/forgot') ?>"><?= $this->t('Forgot your password?') ?></a><?php if ($open) : ?>
        · <a href="<?= $this->url('/account/register') ?>"><?= $this->t('Create an account') ?></a><?php endif; ?></p>

    <?php elseif ($screen === 'register') : ?>
    <form class="l-form__form" method="post" action="<?= $this->url('/account/register') ?>">
        <?= $this->insert('partials/csrf') ?>
        <?= $trap ?>
        <?= $field('name', $said->t('Name'), 'text', 'name', $old['name'] ?? '') ?>
        <?= $field('email', $said->t('Email'), 'email', 'email', $old['email'] ?? '') ?>
        <?= $field('password', $said->t('Password, at least 12 characters'), 'password', 'new-password') ?>
        <?= $button($said->t('Create an account')) ?>
    </form>
    <p><a href="<?= $this->url('/account/sign-in') ?>"><?= $this->t('I have an account') ?></a></p>

    <?php elseif ($screen === 'forgot') : ?>
    <form class="l-form__form" method="post" action="<?= $this->url('/account/forgot') ?>">
        <?= $this->insert('partials/csrf') ?>
        <?= $trap ?>
        <?= $field('email', $said->t('Email'), 'email', 'email') ?>
        <?= $button($said->t('Send me a link')) ?>
    </form>

    <?php elseif ($screen === 'reset') : ?>
    <form class="l-form__form" method="post" action="<?= $this->url('/account/reset') ?>">
        <?= $this->insert('partials/csrf') ?>
        <input type="hidden" name="t" value="<?= $this->e($token) ?>">
        <?= $field('password', $said->t('New password, at least 12 characters'), 'password', 'new-password') ?>
        <?= $button($said->t('Set the password')) ?>
    </form>

    <?php elseif ($screen === 'profile' && $member !== null) : ?>
    <form class="l-form__form" method="post" action="<?= $this->url('/account') ?>">
        <?= $this->insert('partials/csrf') ?>
        <?= $field('name', $said->t('Name'), 'text', 'name', $member['name']) ?>
        <div class="l-form__field"><span class="l-form__label"><?= $this->t('Email') ?></span><?= $this->e($member['email']) ?></div>
        <?= $field('password', $said->t('New password'), 'password', 'new-password', '', false) ?>
        <?= $field('current', $said->t('Current password'), 'password', 'current-password', '', false) ?>
        <?= $button($said->t('Save')) ?>
    </form>
    <form class="l-form__form account__out" method="post" action="<?= $this->url('/account/sign-out') ?>">
        <?= $this->insert('partials/csrf') ?>
        <?= $button($said->t('Sign out')) ?>
    </form>
    <details class="account__delete">
        <summary><?= $this->t('Delete my account') ?></summary>
        <form class="l-form__form" method="post" action="<?= $this->url('/account/delete') ?>">
            <?= $this->insert('partials/csrf') ?>
            <?= $field('delete', $said->t('Current password'), 'password', 'current-password') ?>
            <?= $button($said->t('Delete my account')) ?>
        </form>
    </details>
    <?php endif; ?>
</section>

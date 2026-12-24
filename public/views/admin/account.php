<?php

declare(strict_types=1);

/**
 * The signed-in user's own account: profile, password, the second step at
 * sign-in and the browsers that are signed in.
 *
 * @var \Dotify\Lumos\View $this
 * @var array<string, string> $errors already translated
 * @var array<string, mixed> $old
 * @var array{id: int, src: string}|null $picture
 * @var array<string, string> $locales code => name
 * @var list<array{id: int, name: string, created_at: string, last_used_at: string|null, backed_up: bool}> $passkeys
 * @var int $recoveryCodesLeft
 * @var list<array{id: string, ip: string, user_agent: string, method: string, created_at: string, last_seen_at: string, current: bool}> $sessions
 * @var bool $confirmed
 */
/** @var \Dotify\Lumos\App $app */
$app = $this->get('app');
$user = $app->auth()->user();
if ($user === null) {
    return;
}
$this->layout('admin/layout', ['title' => $this->translator()->t('Your account')]);
$value = static fn (string $key, string $default): string => is_string($old[$key] ?? null) ? $old[$key] : $default;
// Other ways in that modules add and the user connects, such as Microsoft: [label, path, icon, connected].
$providers = $app->events->filter('account.providers', []);
$providers = is_array($providers) ? $providers : [];
$methods = [
    'password' => $this->translator()->t('Password'),
    'totp' => $this->translator()->t('Password and app code'),
    'recovery-code' => $this->translator()->t('Password and recovery code'),
    'passkey' => $this->translator()->t('Passkey'),
    'installer' => $this->translator()->t('Installation'),
];
?>
<header class="page__header">
    <div>
        <h1 class="page__title"><?= $this->t('Your account') ?></h1>
    </div>
</header>
<div class="page__body">
    <section class="card" aria-labelledby="profile-title">
        <div class="card__header"><h2 class="card__title" id="profile-title"><?= $this->t('Profile') ?></h2></div>
        <form class="card__body form" method="post" action="<?= $this->url('/admin/account') ?>">
            <?= $this->insert('partials/csrf') ?>
            <div class="grid grid--2">
                <div class="field">
                    <label class="field__label" for="name"><?= $this->t('Name') ?></label>
                    <input class="input" id="name" name="name" autocomplete="name" required maxlength="190"
                        value="<?= $this->e($value('name', $user->name)) ?>"<?= isset($errors['name']) ? ' aria-invalid="true" aria-describedby="name-error"' : '' ?>>
                    <?= $this->insert('partials/error', ['message' => $errors['name'] ?? null, 'id' => 'name-error']) ?>
                </div>
                <div class="field">
                    <label class="field__label" for="email"><?= $this->t('Email') ?></label>
                    <input class="input" id="email" name="email" type="email" autocomplete="email" required
                        value="<?= $this->e($value('email', $user->email)) ?>"<?= isset($errors['email']) ? ' aria-invalid="true" aria-describedby="email-error"' : '' ?>>
                    <?= $this->insert('partials/error', ['message' => $errors['email'] ?? null, 'id' => 'email-error']) ?>
                </div>
            </div>
            <div class="field">
                <label class="field__label" for="locale"><?= $this->t('Language of the admin') ?></label>
                <select class="select" id="locale" name="locale">
                    <option value=""><?= $this->t('The site’s language') ?></option>
                    <?php foreach ($locales as $code => $language) : ?>
                    <option value="<?= $this->e($code) ?>"<?= $value('locale', $user->locale ?? '') === $code ? ' selected' : '' ?>><?= $this->e($language) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label class="field__label" for="bio"><?= $this->t('Bio') ?></label>
                <textarea class="textarea" id="bio" name="bio" rows="3" maxlength="500"<?= isset($errors['bio']) ? ' aria-invalid="true" aria-describedby="bio-error"' : '' ?>><?= $this->e($value('bio', $user->bio)) ?></textarea>
                <?= $this->insert('partials/error', ['message' => $errors['bio'] ?? null, 'id' => 'bio-error']) ?>
            </div>
            <?= $this->insert('partials/image-field', [
                'name' => 'picture', 'label' => $this->translator()->t('Picture'), 'image' => $picture,
                'error' => $this->insert('partials/error', ['message' => $errors['picture'] ?? null, 'id' => 'picture-error']),
            ]) ?>
            <div class="form-actions"><button class="button button--primary" type="submit"><?= $this->t('Save') ?></button></div>
        </form>
    </section>

    <section class="card" aria-labelledby="password-title">
        <div class="card__header"><h2 class="card__title" id="password-title"><?= $this->t('Password') ?></h2></div>
        <?php if ($user->passwordHash === null) : ?>
        <p class="card__body muted"><?= $this->t('Ask an administrator for a link to set your password.') ?></p>
        <?php else : ?>
        <form class="card__body form" method="post" action="<?= $this->url('/admin/account/password') ?>">
            <?= $this->insert('partials/csrf') ?>
            <input type="email" name="username" autocomplete="username" value="<?= $this->e($user->email) ?>" hidden>
            <div class="grid grid--2">
                <div class="field">
                    <label class="field__label" for="current_password"><?= $this->t('Current password') ?></label>
                    <input class="input" id="current_password" name="current_password" type="password" autocomplete="current-password" required
                        <?= isset($errors['current_password']) ? 'aria-invalid="true" aria-describedby="current-password-error"' : '' ?>>
                    <?= $this->insert('partials/error', ['message' => $errors['current_password'] ?? null, 'id' => 'current-password-error']) ?>
                </div>
                <div class="field">
                    <label class="field__label" for="new_password"><?= $this->t('New password') ?></label>
                    <input class="input" id="new_password" name="new_password" type="password" autocomplete="new-password" required minlength="12" maxlength="200"
                        <?= isset($errors['new_password'])
                            ? 'aria-invalid="true" aria-describedby="new-password-hint new-password-error"'
                            : 'aria-describedby="new-password-hint"' ?>>
                    <span class="field__hint" id="new-password-hint"><?= $this->t('At least 12 characters') ?></span>
                    <?= $this->insert('partials/error', ['message' => $errors['new_password'] ?? null, 'id' => 'new-password-error']) ?>
                </div>
            </div>
            <div class="form-actions">
                <button class="button button--primary" type="submit"><?= $this->t('Change password') ?></button>
                <span class="text-sm muted"><?= $this->t('Other browsers will be signed out.') ?></span>
            </div>
        </form>
        <?php endif; ?>
    </section>

    <section class="card" aria-labelledby="two-step-title">
        <div class="card__header">
            <h2 class="card__title" id="two-step-title"><?= $this->t('Sign-in protection') ?></h2>
            <?php if ($passkeys !== [] || $user->hasTotp) : ?>
            <span class="badge badge--success"><?= $this->icon('shield-check', 'icon icon--sm') ?> <?= $this->t('On') ?></span>
            <?php else : ?>
            <span class="badge badge--warning"><?= $this->t('Off') ?></span>
            <?php endif; ?>
        </div>
        <div class="card__body stack">
            <h3 class="field__label" title="<?= $this->t('Fingerprint, face or device PIN instead of a password') ?>"><?= $this->t('Passkeys') ?></h3>
            <?php if ($passkeys !== []) : ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th scope="col"><?= $this->t('Passkey') ?></th><th scope="col"><?= $this->t('Added') ?></th><th scope="col"><?= $this->t('Last used') ?></th><th scope="col"><span class="visually-hidden"><?= $this->t('Actions') ?></span></th></tr></thead>
                    <tbody>
                    <?php foreach ($passkeys as $passkey) : ?>
                        <tr>
                            <td>
                                <?= $this->icon('finger-print', 'icon icon--sm') ?> <?= $this->e($passkey['name']) ?>
                                <?php if ($passkey['backed_up']) : ?><span class="badge badge--neutral"><?= $this->t('Synced') ?></span><?php endif; ?>
                            </td>
                            <td><?= $this->date($passkey['created_at'], 'Y-m-d') ?></td>
                            <td><?= $passkey['last_used_at'] === null ? $this->t('Never') : $this->date($passkey['last_used_at']) ?></td>
                            <td class="table__actions">
                                <form method="post" action="<?= $this->url('/admin/account/passkeys/' . $passkey['id'] . '/delete') ?>"
                                    data-confirm="<?= $this->t('Remove the passkey “%s”? You will not be able to sign in with it any more.', $passkey['name']) ?>">
                                    <?= $this->insert('partials/csrf') ?>
                                    <button class="button button--ghost button--small" type="submit"><?= $this->icon('trash', 'icon icon--sm') ?> <?= $this->t('Remove') ?></button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
            <?php if ($confirmed) : ?>
            <div class="input-group" data-passkey-only hidden>
                <label class="visually-hidden" for="passkey-name"><?= $this->t('Name of the new passkey') ?></label>
                <input class="input" id="passkey-name" maxlength="100" placeholder="<?= $this->t('For example: Work laptop') ?>">
                <button class="button button--secondary" type="button"
                    data-passkey="create"
                    data-options="<?= $this->url('/admin/account/passkeys/options') ?>"
                    data-verify="<?= $this->url('/admin/account/passkeys') ?>"
                    data-name="passkey-name"
                    data-error="passkey-error"
                    data-cancelled="<?= $this->t('Adding the passkey was cancelled.') ?>">
                    <?= $this->icon('plus', 'icon icon--sm') ?> <?= $this->t('Add a passkey') ?>
                </button>
            </div>
            <p class="field__error" id="passkey-error" role="alert" hidden></p>
            <?php else : ?>
            <p><a class="button button--secondary" href="<?= $this->url('/admin/confirm', ['return' => '/admin/account']) ?>"><?= $this->icon('plus', 'icon icon--sm') ?> <?= $this->t('Add a passkey') ?></a></p>
            <?php endif; ?>
            <p class="text-sm muted" data-passkey-unsupported hidden><?= $this->t('This browser cannot use passkeys.') ?></p>

            <hr>
            <h3 class="field__label" title="<?= $this->t('A code from the app after the password') ?>"><?= $this->t('Authenticator app') ?></h3>
            <?php if ($user->hasTotp) : ?>
            <div class="cluster cluster--between">
                <p><?= $this->icon('check-circle', 'icon icon--sm') ?> <?= $this->t('Codes from your authenticator app are on.') ?></p>
                <form method="post" action="<?= $this->url('/admin/account/two-factor/disable') ?>"
                    data-confirm="<?= $this->t('Turn off codes from the authenticator app?') ?>">
                    <?= $this->insert('partials/csrf') ?>
                    <button class="button button--ghost button--small" type="submit"><?= $this->t('Turn off') ?></button>
                </form>
            </div>
            <?php else : ?>
            <p><a class="button button--secondary" href="<?= $this->url('/admin/account/two-factor') ?>"><?= $this->icon('device-phone-mobile', 'icon icon--sm') ?> <?= $this->t('Set up an authenticator app') ?></a></p>
            <?php endif; ?>

            <?php foreach ($providers as $provider) : ?>
                <?php if (is_array($provider) && is_string($provider['label'] ?? null) && is_string($provider['path'] ?? null)) : ?>
            <hr>
            <h3 class="field__label"><?= $this->e($provider['label']) ?></h3>
                    <?php if (($provider['connected'] ?? false) === true) : ?>
            <p><?= $this->icon('check-circle', 'icon icon--sm') ?> <?= $this->t('Connected') ?></p>
                    <?php else : ?>
            <p><a class="button button--secondary" href="<?= $this->url($provider['path']) ?>"><?=
                $this->icon(is_string($provider['icon'] ?? null) ? $provider['icon'] : 'key', 'icon icon--sm') ?> <?= $this->t('Connect') ?></a></p>
                    <?php endif; ?>
                <?php endif; ?>
            <?php endforeach; ?>

            <?php if ($passkeys !== [] || $user->hasTotp) : ?>
            <hr>
            <h3 class="field__label"><?= $this->t('Recovery codes') ?></h3>
            <div class="cluster cluster--between">
                <p><?= $this->plural('%d recovery code is left. Each one works once, if you lose your passkeys and phone.', '%d recovery codes are left. Each one works once, if you lose your passkeys and phone.', $recoveryCodesLeft) ?></p>
                <form method="post" action="<?= $this->url('/admin/account/recovery-codes') ?>"
                    data-confirm="<?= $this->t('Make new recovery codes? The old ones stop working.') ?>">
                    <?= $this->insert('partials/csrf') ?>
                    <button class="button button--ghost button--small" type="submit"><?= $this->t('Make new codes') ?></button>
                </form>
            </div>
            <?php endif; ?>
        </div>
    </section>

    <section class="card" aria-labelledby="sessions-title">
        <div class="card__header"><h2 class="card__title" id="sessions-title"><?= $this->t('Where you are signed in') ?></h2></div>
        <div class="card__body">
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th scope="col"><?= $this->t('Browser') ?></th><th scope="col"><?= $this->t('Signed in with') ?></th><th scope="col"><?= $this->t('Last active') ?></th><th scope="col"><span class="visually-hidden"><?= $this->t('Actions') ?></span></th></tr></thead>
                    <tbody>
                    <?php foreach ($sessions as $session) : ?>
                        <tr>
                            <td>
                                <span class="truncate" title="<?= $this->e($session['user_agent']) ?>"><?= $this->e(mb_strimwidth($session['user_agent'], 0, 60, '…')) ?></span>
                                <span class="text-sm muted mono"><?= $this->e($session['ip']) ?></span>
                            </td>
                            <td><?= $this->e($methods[$session['method']] ?? $session['method']) ?></td>
                            <td><?= $this->date($session['last_seen_at']) ?></td>
                            <td class="table__actions">
                                <?php if ($session['current']) : ?>
                                <span class="badge badge--accent"><?= $this->t('This browser') ?></span>
                                <?php else : ?>
                                <form method="post" action="<?= $this->url('/admin/account/sessions/' . $session['id'] . '/revoke') ?>">
                                    <?= $this->insert('partials/csrf') ?>
                                    <button class="button button--ghost button--small" type="submit"><?= $this->t('Sign out') ?></button>
                                </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>
</div>

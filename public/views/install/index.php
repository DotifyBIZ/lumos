<?php

declare(strict_types=1);

/**
 * The installer: setup code, database, then the site and its first owner.
 *
 * @var \Dotify\Lumos\View $this
 * @var string $step code|database|site|unwritable
 * @var array<string, string> $errors already translated
 * @var array<string, mixed> $old
 * @var array<string, string> $locales
 * @var string $codeFile
 */
$this->layout('auth/layout', ['title' => $this->translator()->t('Install Lumos'), 'install' => $step]);
$value = fn (string $name, string $default = ''): string => $this->e(is_scalar($old[$name] ?? null) ? (string) $old[$name] : $default);
$invalid = fn (string $name): string => isset($errors[$name]) ? 'aria-invalid="true" aria-describedby="' . $name . '-error"' : '';
$steps = ['code' => $this->t('Setup code'), 'database' => $this->t('Database'), 'site' => $this->t('Your site')];
$position = array_search($step, array_keys($steps), true);
// The cursor waits in the first field that needs fixing, else in the step's first field.
$first = ['code' => 'code', 'database' => 'name', 'site' => 'site_name'][$step] ?? '';
$focusOn = $errors === [] ? $first : (string) array_key_first($errors);
$focus = fn (string $field): string => $field === $focusOn ? ' autofocus' : '';
$reveal = fn (string $field): string => '<button class="reveal__button" type="button" data-reveal="' . $field . '" aria-pressed="false" aria-label="'
    . $this->t('Show password') . '">' . $this->icon('eye') . $this->icon('eye-slash') . '</button>';
?>
<section class="auth__card" aria-labelledby="install-title">
    <?php if ($step !== 'unwritable') : ?>
    <form class="install-language" method="post" action="<?= $this->url('/install') ?>">
        <?= $this->insert('partials/csrf') ?>
        <input type="hidden" name="step" value="language">
        <?= $this->icon('language', 'icon icon--sm') ?>
        <select class="install-language__select" name="locale" aria-label="<?= $this->t('Language') ?>" data-autosubmit>
            <?php foreach ($locales as $code => $name) : ?>
            <option value="<?= $this->e($code) ?>"<?= $code === $this->translator()->locale() ? ' selected' : '' ?>><?= $this->e($name) ?></option>
            <?php endforeach; ?>
        </select>
        <noscript><button class="button button--small" type="submit"><?= $this->t('Change') ?></button></noscript>
    </form>
    <ol class="steps" aria-label="<?= $this->t('Installation') ?>">
        <?php foreach (array_keys($steps) as $index => $key) : ?>
        <li class="steps__item<?= $position !== false && $index < $position ? ' steps__item--done' : '' ?>"<?= $key === $step ? ' aria-current="step"' : '' ?>><?= $steps[$key] ?></li>
        <?php endforeach; ?>
    </ol>
    <?php endif; ?>

    <?php if ($step === 'unwritable') : ?>
    <div class="stack stack--sm">
        <h1 class="auth__title" id="install-title"><?= $this->t('Lumos cannot write its settings') ?></h1>
        <p class="auth__text"><?= $this->t('Allow the web server to write to the config folder, for example with your host\'s file manager, then reload this page.') ?></p>
    </div>

    <?php elseif ($step === 'code') : ?>
    <div class="stack stack--sm">
        <h1 class="auth__title" id="install-title"><?= $this->t('Welcome to Lumos') ?></h1>
        <p class="auth__text"><?= $this->t('To prove this site is yours, open %s on your server, for example over FTP, and copy the setup code it holds.', $codeFile) ?></p>
    </div>
    <form class="form" method="post" action="<?= $this->url('/install') ?>" data-busy>
        <?= $this->insert('partials/csrf') ?>
        <input type="hidden" name="step" value="code">
        <div class="field">
            <label class="field__label" for="code"><?= $this->t('Setup code') ?></label>
            <input class="input input--code" id="code" name="code" type="text" value="<?= $value('code') ?>" autocomplete="off" autocapitalize="characters" spellcheck="false" maxlength="40" required placeholder="XXXX-XXXX-XXXX-XXXX" <?= $invalid('code') ?><?= $focus('code') ?>>
            <?= $this->insert('partials/error', ['message' => $errors['code'] ?? null, 'id' => 'code-error']) ?>
        </div>
        <button class="button button--primary button--block" type="submit"><?= $this->t('Continue') ?></button>
    </form>

    <?php elseif ($step === 'database') : ?>
    <div class="stack stack--sm">
        <h1 class="auth__title" id="install-title"><?= $this->t('Connect the database') ?></h1>
        <p class="auth__text"><?= $this->t('Your host gives you these details when you create a MySQL or MariaDB database. Use an empty one.') ?></p>
    </div>
    <form class="form" method="post" action="<?= $this->url('/install') ?>" data-busy>
        <?= $this->insert('partials/csrf') ?>
        <input type="hidden" name="step" value="database">
        <?= $this->insert('partials/error', ['message' => $errors['host'] ?? null, 'id' => 'host-error']) ?>
        <div class="field">
            <label class="field__label" for="name"><?= $this->t('Database name') ?></label>
            <input class="input" id="name" name="name" type="text" value="<?= $value('name') ?>" required autocomplete="off" spellcheck="false" <?= $invalid('name') ?><?= $focus('name') ?>>
            <?= $this->insert('partials/error', ['message' => $errors['name'] ?? null, 'id' => 'name-error']) ?>
        </div>
        <div class="field">
            <label class="field__label" for="user"><?= $this->t('User') ?></label>
            <input class="input" id="user" name="user" type="text" value="<?= $value('user') ?>" required autocomplete="off" spellcheck="false" <?= $invalid('user') ?><?= $focus('user') ?>>
            <?= $this->insert('partials/error', ['message' => $errors['user'] ?? null, 'id' => 'user-error']) ?>
        </div>
        <div class="field">
            <label class="field__label" for="password"><?= $this->t('Password') ?></label>
            <div class="reveal">
                <input class="input" id="password" name="password" type="password" autocomplete="off">
                <?= $reveal('password') ?>
            </div>
        </div>
        <div class="field-pair">
            <div class="field">
                <label class="field__label" for="host"><?= $this->t('Server') ?></label>
                <input class="input" id="host" name="host" type="text" value="<?= $value('host', 'localhost') ?>" required spellcheck="false" <?= $invalid('host') ?><?= $focus('host') ?>>
            </div>
            <div class="field">
                <label class="field__label" for="port"><?= $this->t('Port') ?></label>
                <input class="input" id="port" name="port" type="text" inputmode="numeric" pattern="[0-9]{1,5}" maxlength="5" value="<?= $value('port', '3306') ?>" required <?= $invalid('port') ?><?= $focus('port') ?>>
            </div>
        </div>
        <?= $this->insert('partials/error', ['message' => $errors['port'] ?? null, 'id' => 'port-error']) ?>
        <button class="button button--primary button--block" type="submit"><?= $this->t('Connect') ?></button>
    </form>

    <?php else : ?>
    <div class="stack stack--sm">
        <h1 class="auth__title" id="install-title"><?= $this->t('Name your site and yourself') ?></h1>
        <p class="auth__text"><?= $this->t('You will be the owner: the one account that can do everything.') ?></p>
    </div>
    <form class="form" method="post" action="<?= $this->url('/install') ?>" data-busy>
        <?= $this->insert('partials/csrf') ?>
        <input type="hidden" name="step" value="site">
        <div class="field">
            <label class="field__label" for="site_name"><?= $this->t('Site name') ?></label>
            <input class="input" id="site_name" name="site_name" type="text" value="<?= $value('site_name') ?>" required maxlength="190" <?= $invalid('site_name') ?><?= $focus('site_name') ?>>
            <?= $this->insert('partials/error', ['message' => $errors['site_name'] ?? null, 'id' => 'site_name-error']) ?>
        </div>
        <div class="field">
            <label class="field__label" for="owner_name"><?= $this->t('Your name') ?></label>
            <input class="input" id="owner_name" name="owner_name" type="text" value="<?= $value('owner_name') ?>" required autocomplete="name" <?= $invalid('name') ?><?= $focus('name') ?>>
            <?= $this->insert('partials/error', ['message' => $errors['name'] ?? null, 'id' => 'name-error']) ?>
        </div>
        <div class="field">
            <label class="field__label" for="email"><?= $this->t('Email') ?></label>
            <input class="input" id="email" name="email" type="email" value="<?= $value('email') ?>" required autocomplete="username" spellcheck="false" <?= $invalid('email') ?><?= $focus('email') ?>>
            <?= $this->insert('partials/error', ['message' => $errors['email'] ?? null, 'id' => 'email-error']) ?>
        </div>
        <div class="field">
            <label class="field__label" for="password"><?= $this->t('Password') ?></label>
            <div class="reveal">
                <input class="input" id="password" name="password" type="password" minlength="12" required autocomplete="new-password" <?= $invalid('password') ?: 'aria-describedby="password-hint"' ?><?= $focus('password') ?>>
                <?= $reveal('password') ?>
            </div>
            <span class="field__hint" id="password-hint"><?= $this->t('At least 12 characters') ?></span>
            <?= $this->insert('partials/error', ['message' => $errors['password'] ?? null, 'id' => 'password-error']) ?>
        </div>
        <button class="button button--primary button--block" type="submit"><?= $this->t('Install') ?></button>
    </form>
    <?php endif; ?>
</section>

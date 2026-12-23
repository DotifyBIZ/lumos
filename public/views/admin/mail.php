<?php

declare(strict_types=1);

/**
 * How the site sends mail, and a test message (MailController).
 *
 * @var \Dotify\Lumos\View $this
 * @var array<string, string> $errors already translated
 * @var array<string, mixed> $old
 * @var array<string, string> $values the stored settings
 * @var array<string, bool> $secrets whether each secret is stored
 * @var string $me the signed-in user's address
 */
$t = $this->translator();
$this->layout('admin/layout', ['title' => $t->t('Mail')]);
$value = static fn (string $key): string => is_string($old[$key] ?? null) ? $old[$key] : ($values[$key] ?? '');
$invalid = static fn (string $key): string => isset($errors[$key]) ? ' aria-invalid="true" aria-describedby="' . $key . '-error"' : '';
$error = fn (string $key): string => $this->insert('partials/error', ['message' => $errors[$key] ?? null, 'id' => $key . '-error']);
$secret = fn (string $key): string => $secrets[$key]
    ? ' placeholder="••••••••" title="' . $this->e($t->t('Stored. Leave it empty to keep it.')) . '"' : '';
?>
<header class="page__header">
    <div>
        <h1 class="page__title"><?= $this->t('Mail') ?></h1>
    </div>
</header>
<div class="page__body">
    <section class="card">
        <form class="card__body form mail-form" method="post" action="<?= $this->url('/admin/mail') ?>">
            <?= $this->insert('partials/csrf') ?>
            <div class="field">
                <label class="field__label" for="transport"><?= $this->t('Sent through') ?></label>
                <select class="select" id="transport" name="transport">
                    <?php foreach (['mail' => $t->t('The host\'s mail()'), 'smtp' => 'SMTP', 'graph' => 'Microsoft 365'] as $key => $label) : ?>
                    <option value="<?= $key ?>"<?= $value('transport') === $key ? ' selected' : '' ?>><?= $this->e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="grid grid--2">
                <div class="field">
                    <label class="field__label" for="from"><?= $this->t('Sender address') ?></label>
                    <input class="input" id="from" name="from" type="email" required maxlength="190" autocomplete="off" spellcheck="false"
                        value="<?= $this->e($value('from')) ?>"<?= $invalid('from') ?>>
                    <?= $error('from') ?>
                </div>
                <div class="field">
                    <label class="field__label" for="from_name"><?= $this->t('Sender name') ?></label>
                    <input class="input" id="from_name" name="from_name" maxlength="190" autocomplete="off"
                        value="<?= $this->e($value('from_name')) ?>"<?= $invalid('from_name') ?>>
                    <?= $error('from_name') ?>
                </div>
            </div>
            <fieldset class="fieldset form" data-transport="smtp">
                <legend class="fieldset__legend">SMTP</legend>
                <div class="grid grid--2">
                    <div class="field">
                        <label class="field__label" for="smtp_host"><?= $this->t('Server') ?></label>
                        <input class="input" id="smtp_host" name="smtp_host" maxlength="253" autocomplete="off" spellcheck="false" placeholder="smtp.example.com"
                            value="<?= $this->e($value('smtp_host')) ?>"<?= $invalid('smtp_host') ?>>
                        <?= $error('smtp_host') ?>
                    </div>
                    <div class="grid grid--2">
                        <div class="field">
                            <label class="field__label" for="smtp_port"><?= $this->t('Port') ?></label>
                            <input class="input" id="smtp_port" name="smtp_port" type="number" min="1" max="65535" required
                                value="<?= $this->e($value('smtp_port')) ?>"<?= $invalid('smtp_port') ?>>
                            <?= $error('smtp_port') ?>
                        </div>
                        <div class="field">
                            <label class="field__label" for="smtp_security"><?= $this->t('Encryption') ?></label>
                            <select class="select" id="smtp_security" name="smtp_security"<?= $invalid('smtp_security') ?>>
                                <?php foreach (['tls' => 'STARTTLS', 'ssl' => 'SSL/TLS', 'none' => $t->t('None')] as $key => $label) : ?>
                                <option value="<?= $key ?>"<?= $value('smtp_security') === $key ? ' selected' : '' ?>><?= $this->e($label) ?></option>
                                <?php endforeach; ?>
                            </select>
                            <?= $error('smtp_security') ?>
                        </div>
                    </div>
                    <div class="field">
                        <label class="field__label" for="smtp_user"><?= $this->t('User name') ?></label>
                        <input class="input" id="smtp_user" name="smtp_user" maxlength="190" autocomplete="off" spellcheck="false"
                            value="<?= $this->e($value('smtp_user')) ?>"<?= $invalid('smtp_user') ?>>
                        <?= $error('smtp_user') ?>
                    </div>
                    <div class="field">
                        <label class="field__label" for="smtp_password"><?= $this->t('Password') ?></label>
                        <input class="input" id="smtp_password" name="smtp_password" type="password" maxlength="500" autocomplete="new-password"<?= $secret('smtp_password') ?><?= $invalid('smtp_password') ?>>
                        <?= $error('smtp_password') ?>
                    </div>
                </div>
            </fieldset>
            <fieldset class="fieldset form" data-transport="graph">
                <legend class="fieldset__legend">Microsoft 365</legend>
                <div class="grid grid--2">
                    <div class="field">
                        <label class="field__label" for="graph_tenant"><?= $this->t('Tenant ID') ?></label>
                        <input class="input" id="graph_tenant" name="graph_tenant" maxlength="253" autocomplete="off" spellcheck="false"
                            value="<?= $this->e($value('graph_tenant')) ?>"<?= $invalid('graph_tenant') ?>>
                        <?= $error('graph_tenant') ?>
                    </div>
                    <div class="field">
                        <label class="field__label" for="graph_client"><?= $this->t('Client ID') ?></label>
                        <input class="input" id="graph_client" name="graph_client" maxlength="36" autocomplete="off" spellcheck="false"
                            title="<?= $this->t('An Entra app with the Mail.Send application permission') ?>"
                            value="<?= $this->e($value('graph_client')) ?>"<?= $invalid('graph_client') ?>>
                        <?= $error('graph_client') ?>
                    </div>
                    <div class="field">
                        <label class="field__label" for="graph_secret"><?= $this->t('Client secret') ?></label>
                        <input class="input" id="graph_secret" name="graph_secret" type="password" maxlength="500" autocomplete="new-password"
                            <?= $secret('graph_secret') ?><?= $invalid('graph_secret') ?>>
                        <?= $error('graph_secret') ?>
                    </div>
                </div>
            </fieldset>
            <div class="cluster">
                <button class="button button--primary" type="submit"><?= $this->t('Save') ?></button>
            </div>
        </form>
    </section>
    <section class="card">
        <form class="card__body form" method="post" action="<?= $this->url('/admin/mail/test') ?>">
            <?= $this->insert('partials/csrf') ?>
            <div class="field">
                <label class="field__label" for="to"><?= $this->t('Send a test message to') ?></label>
                <input class="input" id="to" name="to" type="email" required maxlength="190" spellcheck="false" value="<?= $this->e($me) ?>">
            </div>
            <div class="cluster">
                <button class="button button--secondary" type="submit"><?= $this->icon('envelope') ?> <?= $this->t('Send') ?></button>
            </div>
        </form>
    </section>
</div>

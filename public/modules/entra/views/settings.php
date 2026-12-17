<?php

declare(strict_types=1);

/**
 * Microsoft sign-in: the tenant, the app, its secret and which group gives which role (EntraController).
 *
 * @var \Dotify\Lumos\View $this
 * @var array{tenant: string, client: string, map: string} $values
 * @var bool $hasSecret
 * @var string $callback the address to register in Entra
 * @var list<string> $roles role slugs a group may give
 * @var array<string, string> $errors
 */
$t = $this->translator();
$this->layout('admin/layout', ['title' => $t->t('Microsoft sign-in')]);
$invalid = static fn (string $key): string => isset($errors[$key]) ? ' aria-invalid="true" aria-describedby="' . $key . '-error"' : '';
$error = fn (string $key): string => $this->insert('partials/error', ['message' => $errors[$key] ?? null, 'id' => $key . '-error']);
$guid = '00000000-0000-0000-0000-000000000000';
?>
<header class="page__header">
    <div>
        <h1 class="page__title"><?= $this->t('Microsoft sign-in') ?></h1>
    </div>
</header>
<div class="page__body stack">
    <section class="card">
        <form class="card__body form" method="post" action="<?= $this->url('/admin/entra') ?>" autocomplete="off">
            <?= $this->insert('partials/csrf') ?>
            <div class="field">
                <label class="field__label" for="callback"><?= $this->t('Redirect URI') ?></label>
                <div class="input-group">
                    <input class="input mono" id="callback" value="<?= $this->e($callback) ?>" readonly>
                    <button class="button button--secondary" type="button" data-copy="callback" data-copied="<?= $this->t('Copied') ?>">
                        <?= $this->icon('clipboard', 'icon icon--sm') ?> <?= $this->t('Copy') ?>
                    </button>
                </div>
            </div>
            <div class="grid grid--2">
                <div class="field">
                    <label class="field__label" for="tenant"><?= $this->t('Directory (tenant) ID') ?></label>
                    <input class="input mono" id="tenant" name="tenant" spellcheck="false" placeholder="<?= $guid ?>"
                        value="<?= $this->e($values['tenant']) ?>"<?= $invalid('tenant') ?>>
                    <?= $error('tenant') ?>
                </div>
                <div class="field">
                    <label class="field__label" for="client"><?= $this->t('Application (client) ID') ?></label>
                    <input class="input mono" id="client" name="client" spellcheck="false" placeholder="<?= $guid ?>"
                        value="<?= $this->e($values['client']) ?>"<?= $invalid('client') ?>>
                    <?= $error('client') ?>
                </div>
            </div>
            <div class="field">
                <label class="field__label" for="secret"><?= $this->t('Client secret') ?></label>
                <input class="input" id="secret" name="secret" type="password" autocomplete="new-password"
                    placeholder="<?= $hasSecret ? '••••••••' : '' ?>" title="<?= $this->t('Leave empty to keep the saved one') ?>">
            </div>
            <div class="field">
                <label class="field__label" for="map"><?= $this->t('Groups and roles') ?></label>
                <textarea class="input mono" id="map" name="map" rows="5" spellcheck="false"
                    placeholder="<?= $guid ?> = <?= $this->e($roles[0] ?? 'editor') ?>"
                    title="<?= $this->t('One "group ID = role" per line; the first match wins') ?>"<?= $invalid('map') ?>><?=
                    $this->e($values['map']) ?></textarea>
                <?= $error('map') ?>
                <p class="text-sm muted"><?= $this->e(implode(', ', $roles)) ?></p>
            </div>
            <div class="cluster">
                <button class="button button--primary" type="submit"><?= $this->t('Save') ?></button>
            </div>
        </form>
    </section>
</div>

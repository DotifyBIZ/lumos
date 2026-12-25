<?php

declare(strict_types=1);

/**
 * Privacy (PrivacyController): how long the site keeps what, one person's data by their email address, and a draft
 * privacy policy, cookie policy or accessibility statement.
 *
 * @var \Dotify\Lumos\View $this
 * @var string $months
 * @var string $days
 * @var string $email the address looked up; empty before
 * @var array{email: string, account: array<string, string|null>|null, comments: list<array<string, mixed>>,
 *            submissions: list<array<string, mixed>>}|null $found
 * @var array<string, string> $errors
 * @var list<string> $locales the site's languages
 */
$this->layout('admin/layout', ['title' => $this->translator()->t('Privacy')]);
$invalid = static fn (string $key): string => isset($errors[$key]) ? ' aria-invalid="true" aria-describedby="' . $key . '-error"' : '';
$error = fn (string $key): string => $this->insert('partials/error', ['message' => $errors[$key] ?? null, 'id' => $key . '-error']);
?>
<header class="page__header">
    <div>
        <h1 class="page__title"><?= $this->t('Privacy') ?></h1>
    </div>
</header>
<div class="page__body stack">
    <section class="card">
        <form class="card__body form" method="post" action="<?= $this->url('/admin/privacy') ?>">
            <h2 class="card__title"><?= $this->t('How long it is kept') ?></h2>
            <?= $this->insert('partials/csrf') ?>
            <div class="grid grid--2">
                <div class="field">
                    <label class="field__label" for="submissions_months"><?= $this->t('Form submissions, months') ?></label>
                    <input class="input" id="submissions_months" name="submissions_months" type="number" min="1" max="120" required
                        value="<?= $this->e($months) ?>"<?= $invalid('submissions_months') ?>>
                    <?= $error('submissions_months') ?>
                </div>
                <div class="field">
                    <label class="field__label" for="addresses_days"><?= $this->t('IP addresses, days') ?></label>
                    <input class="input" id="addresses_days" name="addresses_days" type="number" min="1" max="3650" required
                        value="<?= $this->e($days) ?>"<?= $invalid('addresses_days') ?>>
                    <?= $error('addresses_days') ?>
                </div>
            </div>
            <div class="cluster">
                <button class="button button--primary" type="submit"><?= $this->t('Save') ?></button>
            </div>
        </form>
    </section>

    <section class="card">
        <div class="card__body stack">
            <h2 class="card__title"><?= $this->t('One person\'s data') ?></h2>
            <form class="input-group" method="get" action="<?= $this->url('/admin/privacy') ?>" role="search">
                <input class="input" name="email" type="email" required value="<?= $this->e($email) ?>"
                    aria-label="<?= $this->t('Email') ?>" placeholder="anna@example.com">
                <button class="button" type="submit"><?= $this->icon('magnifying-glass', 'icon icon--sm') ?> <?= $this->t('Find') ?></button>
            </form>
            <?php if ($found !== null) : ?>
            <ul class="stack">
                <li><?= $found['account'] === null ? $this->t('No visitor account') : $this->t('A visitor account') ?></li>
                <li><?= $this->t('Comments') ?>: <?= count($found['comments']) ?></li>
                <li><?= $this->t('Form submissions') ?>: <?= count($found['submissions']) ?></li>
            </ul>
            <div class="cluster">
                <form method="post" action="<?= $this->url('/admin/privacy/export') ?>">
                    <?= $this->insert('partials/csrf') ?>
                    <input type="hidden" name="email" value="<?= $this->e($found['email']) ?>">
                    <button class="button" type="submit"><?= $this->icon('arrow-down-tray', 'icon icon--sm') ?> <?= $this->t('Export') ?></button>
                </form>
                <form method="post" action="<?= $this->url('/admin/privacy/erase') ?>"
                    data-confirm="<?= $this->t('Erase everything kept about this person? It cannot be undone.') ?>">
                    <?= $this->insert('partials/csrf') ?>
                    <input type="hidden" name="email" value="<?= $this->e($found['email']) ?>">
                    <button class="button button--danger" type="submit"><?= $this->t('Erase') ?></button>
                </form>
            </div>
            <?php endif; ?>
        </div>
    </section>

    <section class="card">
        <form class="card__body form" method="post" action="<?= $this->url('/admin/privacy/page') ?>">
            <h2 class="card__title"><?= $this->t('Legal pages') ?></h2>
            <?= $this->insert('partials/csrf') ?>
            <div class="grid grid--2">
                <div class="field">
                    <label class="field__label" for="legal_document"><?= $this->t('Document') ?></label>
                    <select class="select" id="legal_document" name="document">
                        <option value="privacy"><?= $this->t('Privacy policy') ?></option>
                        <option value="cookies"><?= $this->t('Cookie policy') ?></option>
                        <option value="accessibility"><?= $this->t('Accessibility statement') ?></option>
                    </select>
                </div>
                <?php if (count($locales) > 1) : ?>
                <div class="field">
                    <label class="field__label" for="legal_locale"><?= $this->t('Language') ?></label>
                    <select class="select" id="legal_locale" name="locale">
                        <?php foreach ($locales as $locale) : ?>
                        <option value="<?= $this->e($locale) ?>"><?= $this->e(strtoupper($locale)) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <?php endif; ?>
            </div>
            <div class="cluster">
                <button class="button" type="submit" title="<?= $this->t('A draft from this site\'s settings, to check and publish') ?>">
                    <?= $this->icon('plus', 'icon icon--sm') ?> <?= $this->t('Create a draft') ?>
                </button>
            </div>
        </form>
    </section>
</div>

<?php

declare(strict_types=1);

/**
 * Cookies (CookiesController): the outside tools loaded after consent, the banner, and what visitors allowed.
 *
 * @var \Dotify\Lumos\View $this
 * @var array<string, string> $values
 * @var array<string, string> $errors
 * @var list<array{id: int, title: string}> $pages
 * @var int $version
 * @var array{all: int, some: int, none: int} $totals
 * @var list<array{visitor: string, version: int, statistics: bool, marketing: bool, created_at: string}> $recent
 */
$this->layout('admin/layout', ['title' => $this->translator()->t('Cookies')]);
$invalid = static fn (string $key): string => isset($errors[$key]) ? ' aria-invalid="true" aria-describedby="' . $key . '-error"' : '';
$error = fn (string $key): string => $this->insert('partials/error', ['message' => $errors[$key] ?? null, 'id' => $key . '-error']);
$input = fn (string $key, string $label, string $placeholder): string => '<div class="field">'
    . '<label class="field__label" for="' . $key . '">' . $this->e($label) . '</label>'
    . '<input class="input" id="' . $key . '" name="' . $key . '" value="' . $this->e($values[$key]) . '" placeholder="'
    . $this->e($placeholder) . '" autocomplete="off" spellcheck="false"' . $invalid($key) . '>' . $error($key) . '</div>';
$yes = fn (bool $allowed): string => $allowed ? $this->t('Yes') : $this->t('No');
?>
<header class="page__header">
    <div>
        <h1 class="page__title"><?= $this->t('Cookies') ?></h1>
    </div>
</header>
<div class="page__body stack">
    <form class="stack" method="post" action="<?= $this->url('/admin/cookies') ?>">
        <?= $this->insert('partials/csrf') ?>
        <section class="card">
            <div class="card__body form">
                <h2 class="card__title"><?= $this->t('Outside tools') ?></h2>
                <div class="grid grid--2">
                    <?= $input('ga4', $this->t('Google Analytics 4'), 'G-ABC123XYZ') ?>
                    <?= $input('gtm', $this->t('Google Tag Manager'), 'GTM-ABC1234') ?>
                    <?= $input('matomo_url', $this->t('Matomo address'), 'https://matomo.example.com/') ?>
                    <?= $input('matomo_site', $this->t('Matomo site number'), '1') ?>
                    <?= $input('pixel', $this->t('Meta Pixel'), '123456789012345') ?>
                </div>
            </div>
        </section>
        <section class="card">
            <div class="card__body form">
                <h2 class="card__title"><?= $this->t('Banner') ?></h2>
                <div class="field">
                    <label class="field__label" for="title"><?= $this->t('Title') ?></label>
                    <input class="input" id="title" name="title" maxlength="120" value="<?= $this->e($values['title']) ?>"
                        placeholder="<?= $this->t('Cookies') ?>"<?= $invalid('title') ?>>
                    <?= $error('title') ?>
                </div>
                <div class="field">
                    <label class="field__label" for="text"><?= $this->t('Text') ?></label>
                    <textarea class="textarea" id="text" name="text" rows="3" maxlength="600"
                        placeholder="<?= $this->t('We would like to use cookies to see how the site is used and to measure our ads. You decide.') ?>"
                        <?= $invalid('text') ?>><?= $this->e($values['text']) ?></textarea>
                    <?= $error('text') ?>
                </div>
                <div class="field">
                    <label class="field__label" for="page"><?= $this->t('Privacy policy') ?></label>
                    <select class="select" id="page" name="page"<?= $invalid('page') ?>>
                        <option value="0"><?= $this->t('None') ?></option>
                        <?php foreach ($pages as $page) : ?>
                        <option value="<?= $page['id'] ?>"<?= $values['page'] === (string) $page['id'] ? ' selected' : '' ?>><?= $this->e($page['title']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?= $error('page') ?>
                </div>
                <input type="hidden" name="button" value="">
                <label class="check" title="<?= $this->t('Or link to #cookie-settings from a menu') ?>">
                    <input class="switch" type="checkbox" name="button" value="1"<?= $values['button'] === '1' ? ' checked' : '' ?>>
                    <span><?= $this->t('Button to change the choice') ?></span>
                </label>
                <div class="cluster">
                    <button class="button button--primary" type="submit"><?= $this->t('Save') ?></button>
                </div>
            </div>
        </section>
    </form>

    <section class="card">
        <div class="card__body stack">
            <h2 class="card__title"><?= $this->t('Consent in the last 30 days') ?></h2>
            <div class="grid grid--3">
                <div class="stat"><span class="stat__label"><?= $this->t('Accepted all') ?></span><span class="stat__value"><?= $totals['all'] ?></span></div>
                <div class="stat"><span class="stat__label"><?= $this->t('Chose some') ?></span><span class="stat__value"><?= $totals['some'] ?></span></div>
                <div class="stat"><span class="stat__label"><?= $this->t('Rejected all') ?></span><span class="stat__value"><?= $totals['none'] ?></span></div>
            </div>
            <?php if ($recent !== []) : ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr>
                        <th scope="col"><?= $this->t('When') ?></th>
                        <th scope="col"><?= $this->t('Visitor') ?></th>
                        <th scope="col"><?= $this->t('Statistics') ?></th>
                        <th scope="col"><?= $this->t('Marketing') ?></th>
                        <th scope="col" class="table__num"><?= $this->t('Version') ?></th>
                    </tr></thead>
                    <tbody>
                        <?php foreach ($recent as $row) : ?>
                        <tr>
                            <td><?= $this->date($row['created_at'], 'j.m.Y H:i') ?></td>
                            <td class="mono"><?= $this->e($row['visitor']) ?></td>
                            <td><?= $yes($row['statistics']) ?></td>
                            <td><?= $yes($row['marketing']) ?></td>
                            <td class="table__num"><?= $row['version'] ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
            <form class="cluster" method="post" action="<?= $this->url('/admin/cookies/again') ?>">
                <?= $this->insert('partials/csrf') ?>
                <button class="button" type="submit" title="<?= $this->t('Question version %d', $version) ?>">
                    <?= $this->icon('arrow-path', 'icon icon--sm') ?> <?= $this->t('Ask everyone again') ?>
                </button>
            </form>
        </div>
    </section>
</div>

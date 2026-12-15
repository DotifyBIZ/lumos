<?php

declare(strict_types=1);

/**
 * The site's settings.
 *
 * @var \Dotify\Lumos\View $this
 * @var array<string, string> $errors already translated
 * @var array<string, string> $values the stored settings
 * @var array<string, mixed> $old
 * @var list<array{id: int, path: string, title: string, status: string}> $pages in the main language
 * @var list<string> $themes
 * @var array{id: int, src: string}|null $logo
 * @var list<string> $timezones
 */
$this->layout('admin/layout', ['title' => $this->translator()->t('Settings')]);
$value = static fn (string $key): string => is_string($old[$key] ?? null) ? $old[$key] : $values[$key];
$invalid = static fn (string $key): string => isset($errors[$key]) ? ' aria-invalid="true" aria-describedby="' . $key . '-error"' : '';
?>
<header class="page__header">
    <div>
        <h1 class="page__title"><?= $this->t('Settings') ?></h1>
    </div>
</header>
<div class="page__body">
    <section class="card">
        <form class="card__body form" method="post" action="<?= $this->url('/admin/settings') ?>">
            <?= $this->insert('partials/csrf') ?>
            <div class="field">
                <label class="field__label" for="site_name"><?= $this->t('Site name') ?></label>
                <input class="input" id="site_name" name="site_name" required maxlength="190" autocomplete="off"
                    value="<?= $this->e($value('site_name')) ?>"<?= $invalid('site_name') ?>>
                <?= $this->insert('partials/error', ['message' => $errors['site_name'] ?? null, 'id' => 'site_name-error']) ?>
            </div>
            <?= $this->insert('partials/image-field', [
                'name' => 'logo', 'label' => $this->translator()->t('Logo'), 'image' => $logo,
                'error' => $this->insert('partials/error', ['message' => $errors['logo'] ?? null, 'id' => 'logo-error']),
            ]) ?>
            <div class="field">
                <label class="field__label" for="languages"><?= $this->t('Languages') ?></label>
                <input class="input" id="languages" name="languages" required autocomplete="off" spellcheck="false" placeholder="pl, en"
                    title="<?= $this->t('First is the main language; the others get /code/ addresses') ?>"
                    value="<?= $this->e($value('languages')) ?>"<?= $invalid('languages') ?>>
                <?= $this->insert('partials/error', ['message' => $errors['languages'] ?? null, 'id' => 'languages-error']) ?>
            </div>
            <div class="grid grid--2">
                <div class="field">
                    <label class="field__label" for="front_page"><?= $this->t('Front page') ?></label>
                    <select class="select" id="front_page" name="front_page"<?= $invalid('front_page') ?>>
                        <option value=""><?= $this->t('None: the welcome page') ?></option>
                        <?php foreach ($pages as $page) : ?>
                        <option value="<?= $page['id'] ?>"<?= $value('front_page') === (string) $page['id'] ? ' selected' : '' ?>>
                            <?= str_repeat('— ', substr_count($page['path'], '/') - 1) . $this->e($page['title']) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                    <?= $this->insert('partials/error', ['message' => $errors['front_page'] ?? null, 'id' => 'front_page-error']) ?>
                </div>
                <div class="field">
                    <label class="field__label" for="theme"><?= $this->t('Theme') ?></label>
                    <select class="select" id="theme" name="theme"<?= $invalid('theme') ?>>
                        <?php foreach ($themes as $theme) : ?>
                        <option value="<?= $this->e($theme) ?>"<?= $value('theme') === $theme ? ' selected' : '' ?>><?= $this->e(ucfirst(strtr($theme, '-_', '  '))) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?= $this->insert('partials/error', ['message' => $errors['theme'] ?? null, 'id' => 'theme-error']) ?>
                </div>
                <div class="field">
                    <label class="field__label" for="timezone"><?= $this->t('Time zone') ?></label>
                    <select class="select" id="timezone" name="timezone"<?= $invalid('timezone') ?>>
                        <?php foreach ($timezones as $timezone) : ?>
                        <option<?= $value('timezone') === $timezone ? ' selected' : '' ?>><?= $this->e($timezone) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?= $this->insert('partials/error', ['message' => $errors['timezone'] ?? null, 'id' => 'timezone-error']) ?>
                </div>
            </div>
            <input type="hidden" name="youtube" value="">
            <label class="check" title="<?= $this->t('YouTube then learns of every visitor') ?>">
                <input class="switch" type="checkbox" name="youtube" value="1"<?= $value('youtube') === '1' ? ' checked' : '' ?>>
                <span><?= $this->t('Play YouTube background videos') ?></span>
            </label>
            <div class="form-actions">
                <button class="button button--primary" type="submit"><?= $this->t('Save') ?></button>
            </div>
        </form>
    </section>
</div>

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
 * @var array<string, string> $available installed languages, code => own name
 * @var list<string> $themes
 * @var array{id: int, src: string}|null $logo
 * @var list<string> $timezones
 * @var array<string, string> $contact the stored company and contact details (Contact)
 * @var array<string, array{label: string, every: int}> $tasks the scheduled tasks (Tasks)
 * @var array<string, array{ran_at: string|null, started_by: string|null, error: string|null}> $runs their last runs
 * @var string $cron the line for the host's crontab
 * @var string $address the site's own address
 */
$this->layout('admin/layout', ['title' => $this->translator()->t('Settings')]);
$value = static fn (string $key): string => is_string($old[$key] ?? null) ? $old[$key] : $values[$key];
$contactValue = static fn (string $key): string => is_string($old['contact'][$key] ?? null) ? $old['contact'][$key] : $contact[$key];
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
            <div class="field">
                <label class="field__label" for="tagline"><?= $this->t('Tagline') ?></label>
                <input class="input" id="tagline" name="tagline" maxlength="190" autocomplete="off"
                    value="<?= $this->e($value('tagline')) ?>"<?= $invalid('tagline') ?>>
                <?= $this->insert('partials/error', ['message' => $errors['tagline'] ?? null, 'id' => 'tagline-error']) ?>
            </div>
            <?= $this->insert('partials/image-field', [
                'name' => 'logo', 'label' => $this->translator()->t('Logo'), 'image' => $logo,
                'error' => $this->insert('partials/error', ['message' => $errors['logo'] ?? null, 'id' => 'logo-error']),
            ]) ?>
            <input type="hidden" name="header_name" value="">
            <label class="check">
                <input class="switch" type="checkbox" name="header_name" value="1"<?= $value('header_name') === '1' ? ' checked' : '' ?>>
                <span><?= $this->t('Show the name and tagline beside the logo') ?></span>
            </label>
            <input type="hidden" name="header_search" value="">
            <label class="check">
                <input class="switch" type="checkbox" name="header_search" value="1"<?= $value('header_search') === '1' ? ' checked' : '' ?>>
                <span><?= $this->t('Show a search button in the header') ?></span>
            </label>
            <?php
            $rows = array_values(array_filter(
                is_array($old['languages'] ?? null) ? $old['languages'] : explode(', ', $values['languages']),
                static fn ($code): bool => is_string($code) && $code !== '',
            ));
            $rows[] = '';
            $labels = json_encode([
                'icons' => $this->asset('assets/icons.svg'), 'language' => $this->translator()->t('Language %d'),
                'up' => $this->translator()->t('Move up'), 'down' => $this->translator()->t('Move down'),
                'remove' => $this->translator()->t('Remove'), 'add' => $this->translator()->t('Add a language'),
            ], JSON_THROW_ON_ERROR);
            ?>
            <fieldset class="field" data-language-list="<?= $this->e($labels) ?>"<?= $invalid('languages') ?>>
                <legend class="field__label"><?= $this->t('Languages') ?></legend>
                <div class="stack stack--sm" data-language-rows>
                    <?php foreach ($rows as $i => $code) : ?>
                    <div class="row" data-language-row>
                        <select class="select" name="languages[]" aria-label="<?= $this->t('Language %d', $i + 1) ?>"
                            title="<?= $this->t('First is the main language; the others get /code/ addresses') ?>">
                            <option value="">—</option>
                            <?php foreach ($available + ($code !== '' ? [$code => $code] : []) as $key => $name) : ?>
                            <option value="<?= $this->e((string) $key) ?>"<?= $key === $code ? ' selected' : '' ?>><?= $this->e($name) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?= $this->insert('partials/error', ['message' => $errors['languages'] ?? null, 'id' => 'languages-error']) ?>
            </fieldset>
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
                <div class="field">
                    <label class="field__label" for="largest_mb"><?= $this->t('Largest file (MB)') ?></label>
                    <input class="input" type="number" id="largest_mb" name="largest_mb" min="1" max="512" required
                        value="<?= $this->e($value('largest_mb')) ?>"<?= $invalid('largest_mb') ?>>
                    <?= $this->insert('partials/error', ['message' => $errors['largest_mb'] ?? null, 'id' => 'largest_mb-error']) ?>
                </div>
            </div>
            <input type="hidden" name="youtube" value="">
            <label class="check" title="<?= $this->t('YouTube then learns of every visitor') ?>">
                <input class="switch" type="checkbox" name="youtube" value="1"<?= $value('youtube') === '1' ? ' checked' : '' ?>>
                <span><?= $this->t('Play YouTube background videos') ?></span>
            </label>
            <input type="hidden" name="review" value="">
            <label class="check" title="<?= $this->t('Changes by people who may not publish wait for approval') ?>">
                <input class="switch" type="checkbox" name="review" value="1"<?= $value('review') === '1' ? ' checked' : '' ?>>
                <span><?= $this->t('Review changes before they go live') ?></span>
            </label>
            <input type="hidden" name="one_address" value="">
            <label class="check">
                <input class="switch" type="checkbox" name="one_address" value="1"<?= $value('one_address') === '1' ? ' checked' : '' ?>>
                <span><?= $this->t('Send other addresses to %s', $address) ?></span>
            </label>
            <div class="cluster">
                <input type="hidden" name="comments" value="">
                <label class="check" title="<?= $this->t('Each is shown once approved') ?>">
                    <input class="switch" type="checkbox" name="comments" value="1"<?= $value('comments') === '1' ? ' checked' : '' ?>>
                    <span><?= $this->t('Comments on posts') ?></span>
                </label>
                <select class="select" name="comments_who" aria-label="<?= $this->t('Who may comment') ?>">
                    <option value="everyone"<?= $value('comments_who') !== 'signed-in' ? ' selected' : '' ?>><?= $this->t('Anyone with a name and email') ?></option>
                    <option value="signed-in"<?= $value('comments_who') === 'signed-in' ? ' selected' : '' ?>><?= $this->t('Only people signed in') ?></option>
                </select>
            </div>
            <h2 class="card__title"><?= $this->t('Company and contact') ?></h2>
            <div class="grid grid--2">
                <?php foreach ([
                    'company' => [$this->translator()->t('Company name'), 'text', 'organization'],
                    'tax_id' => [$this->translator()->t('Tax ID'), 'text', 'off'],
                    'phone' => [$this->translator()->t('Phone'), 'tel', 'tel'],
                    'email' => [$this->translator()->t('Email'), 'email', 'email'],
                ] as $key => [$label, $type, $autocomplete]) : ?>
                <div class="field">
                    <label class="field__label" for="contact_<?= $key ?>"><?= $this->e($label) ?></label>
                    <input class="input" id="contact_<?= $key ?>" name="contact[<?= $key ?>]" type="<?= $type ?>" autocomplete="<?= $autocomplete ?>"
                        value="<?= $this->e($contactValue($key)) ?>"<?= $invalid('contact_' . $key) ?>>
                    <?= $this->insert('partials/error', ['message' => $errors['contact_' . $key] ?? null, 'id' => 'contact_' . $key . '-error']) ?>
                </div>
                <?php endforeach; ?>
            </div>
            <div class="field">
                <label class="field__label" for="contact_address"><?= $this->t('Address') ?></label>
                <textarea class="input" id="contact_address" name="contact[address]" rows="3" autocomplete="street-address"<?= $invalid('contact_address') ?>><?=
                    $this->e($contactValue('address')) ?></textarea>
                <?= $this->insert('partials/error', ['message' => $errors['contact_address'] ?? null, 'id' => 'contact_address-error']) ?>
            </div>
            <div class="field">
                <label class="field__label" for="schema"><?= $this->t('Search engines see the site as run by') ?></label>
                <select class="select" id="schema" name="schema">
                    <?php foreach ([
                        'organization' => $this->translator()->t('An organisation'),
                        'local-business' => $this->translator()->t('A local business'),
                        'person' => $this->translator()->t('A person'),
                        'none' => $this->translator()->t('Not said'),
                    ] as $kind => $label) : ?>
                    <option value="<?= $kind ?>"<?= $value('schema') === $kind ? ' selected' : '' ?>><?= $this->e($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field">
                <label class="field__label" for="robots"><?= $this->t('Rules for search engine robots (robots.txt)') ?></label>
                <textarea class="input" id="robots" name="robots" rows="4" spellcheck="false"<?= $invalid('robots') ?>><?=
                    $this->e($value('robots')) ?></textarea>
                <?= $this->insert('partials/error', ['message' => $errors['robots'] ?? null, 'id' => 'robots-error']) ?>
            </div>
            <h2 class="card__title"><?= $this->t('Profiles') ?></h2>
            <div class="grid grid--2">
                <?php foreach (['facebook' => 'Facebook', 'instagram' => 'Instagram', 'x' => 'X', 'linkedin' => 'LinkedIn', 'youtube' => 'YouTube', 'tiktok' => 'TikTok']
                    as $key => $label) : ?>
                <div class="field">
                    <label class="field__label" for="contact_<?= $key ?>"><?= $label ?></label>
                    <input class="input" id="contact_<?= $key ?>" name="contact[<?= $key ?>]" type="url" spellcheck="false" placeholder="https://…"
                        value="<?= $this->e($contactValue($key)) ?>"<?= $invalid('contact_' . $key) ?>>
                    <?= $this->insert('partials/error', ['message' => $errors['contact_' . $key] ?? null, 'id' => 'contact_' . $key . '-error']) ?>
                </div>
                <?php endforeach; ?>
            </div>
            <div class="form-actions">
                <button class="button button--primary" type="submit"><?= $this->t('Save') ?></button>
            </div>
        </form>
    </section>
    <section class="card">
        <div class="card__body stack">
            <h2 class="card__title" id="tasks-title"><?= $this->t('Scheduled tasks') ?></h2>
            <div class="table-wrap">
                <table class="table" aria-labelledby="tasks-title">
                    <thead>
                        <tr>
                            <th scope="col"><?= $this->t('Task') ?></th>
                            <th scope="col"><?= $this->t('Last run') ?></th>
                            <th scope="col"><?= $this->t('Started by') ?></th>
                            <th scope="col"><?= $this->t('Result') ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($tasks as $name => $task) :
                            $run = $runs[$name] ?? ['ran_at' => null, 'started_by' => null, 'error' => null];
                            ?>
                        <tr>
                            <td><?= $this->t($task['label']) ?></td>
                            <td><?= $run['ran_at'] === null ? $this->t('Never') : $this->date($run['ran_at']) ?></td>
                            <td><?= match ($run['started_by']) {
                                'cron' => 'cron',
                                'visit' => $this->t('A visit'),
                                default => '',
                            } ?></td>
                            <td>
                                <?php if ($run['error'] !== null) : ?>
                                <span class="badge badge--danger"><?= $this->t('Failed') ?></span> <span class="text-sm muted"><?= $this->e($run['error']) ?></span>
                                <?php elseif ($run['ran_at'] !== null) : ?>
                                <span class="badge badge--success"><?= $this->t('Done') ?></span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <div class="field">
                <label class="field__label" for="cron">cron</label>
                <input class="input" id="cron" type="text" readonly spellcheck="false" value="<?= $this->e($cron) ?>">
            </div>
        </div>
    </section>
</div>

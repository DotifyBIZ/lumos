<?php

declare(strict_types=1);

use Dotify\Lumos\Import\ImportScripts;

/**
 * Importing a WordPress site: the exporter's address and token, then the steps as they run
 * (assets/import.js), then the report of what came in and what did not; after a dry run, what would.
 *
 * @var \Dotify\Lumos\View $this
 * @var array<string, mixed>|null $state the import that is open, as Importer keeps it
 * @var list<string> $steps
 * @var string $address
 * @var array<string, string> $errors already translated
 * @var list<array{slug: string, name: string, system: bool}> $roles the roles an imported person may get
 * @var bool $entra whether Microsoft sign-in is on
 * @var bool $html whether the admin may add raw HTML, and so a script as the site's own code
 */
$t = $this->translator();
$this->layout('admin/layout', ['title' => $t->t('Import')]);
$labels = [
    'category' => $t->t('Categories'),
    'tag' => $t->t('Tags'),
    'media' => $t->t('Media'),
    'users' => $t->t('Users'),
    'user' => $t->t('Users'),
    'calculators' => $t->t('Calculators'),
    'calculator' => $t->t('Calculators'),
    'templates' => $t->t('Templates'),
    'page' => $t->t('Pages'),
    'post' => $t->t('Posts'),
    'custom' => $t->t('Other entries'),
    'entry' => $t->t('Other entries'),
    'type' => $t->t('Content types'),
    'language' => $t->t('Languages'),
    'parents' => $t->t('Page order'),
    'menus' => $t->t('Menus'),
    'links' => $t->t('Links'),
    'comments' => $t->t('Comments'),
    'comment' => $t->t('Comments'),
    'submissions' => $t->t('Submissions'),
    'submission' => $t->t('Submissions'),
    'redirects' => $t->t('Redirects'),
    'redirect' => $t->t('Redirects'),
    'fonts' => $t->t('Fonts'),
    'font' => $t->t('Fonts'),
    'menu' => $t->t('Menus'),
    'part' => $t->t('Headers and footers'),
    'parts' => $t->t('Headers and footers'),
    'setting' => $t->t('Settings'),
    'scripts' => $t->t('Page scripts'),
];
$invalid = static fn (string $key): string => isset($errors[$key]) ? ' aria-invalid="true" aria-describedby="' . $key . '-error"' : '';
$finished = $state !== null && $state['finished_at'] !== null;
$dry = $state !== null && ($state['dry'] ?? false);
$choosing = isset($state['roster']);
$places = ['head' => $t->t('Head'), 'body' => $t->t('Body'), 'foot' => $t->t('Foot'), 'snippet' => $t->t('Code snippet')];
$tools = [
    'ga4' => $t->t('Google Analytics 4'), 'gtm' => $t->t('Google Tag Manager'), 'matomo' => $t->t('Matomo'), 'pixel' => $t->t('Meta Pixel'),
    'hotjar' => $t->t('Hotjar'), 'clarity' => $t->t('Microsoft Clarity'), 'linkedin' => $t->t('LinkedIn Insight Tag'),
];
$categories = ['statistics' => $t->t('Statistics'), 'marketing' => $t->t('Marketing')];
$what = ['created' => $t->t('New'), 'updated' => $t->t('Updated'), 'skipped' => $t->t('Skipped')];
?>
<header class="page__header">
    <div>
        <h1 class="page__title"><?= $this->t('Import') ?></h1>
    </div>
    <div class="page__actions">
        <a class="button button--secondary" href="<?= $this->url('/admin/import/compare') ?>"><?= $this->icon('clipboard-document-check') ?> <?= $this->t('Compare pages') ?></a>
    </div>
</header>
<div class="page__body stack">
    <?php if (isset($errors['import'])) : ?>
    <div class="alert alert--danger" role="alert"><?= $this->icon('x-circle') ?><div><p class="alert__text"><?= $this->e($errors['import']) ?></p></div></div>
    <?php endif; ?>

    <?php if ($state === null) : ?>
    <section class="card">
        <form class="card__body form" method="post" action="<?= $this->url('/admin/import') ?>">
            <?= $this->insert('partials/csrf') ?>
            <div class="field">
                <label class="field__label" for="address"><?= $this->t('WordPress site address') ?></label>
                <input class="input" id="address" name="address" type="url" required autocomplete="off" spellcheck="false" placeholder="https://"
                    value="<?= $this->e($address) ?>"<?= $invalid('address') ?>>
                <?= $this->insert('partials/error', ['message' => $errors['address'] ?? null, 'id' => 'address-error']) ?>
            </div>
            <div class="field">
                <label class="field__label" for="token"><?= $this->t('Token') ?></label>
                <input class="input" id="token" name="token" type="password" required autocomplete="off" spellcheck="false"
                    title="<?= $this->t('From Tools → Lumos export on the WordPress site') ?>"<?= $invalid('token') ?>>
                <?= $this->insert('partials/error', ['message' => $errors['token'] ?? null, 'id' => 'token-error']) ?>
            </div>
            <div class="form-actions">
                <button class="button button--primary" type="submit"><?= $this->icon('arrow-down-tray') ?> <?= $this->t('Import the site') ?></button>
                <button class="button button--secondary" type="submit" name="dry" value="1"><?= $this->t('Dry run') ?></button>
            </div>
        </form>
    </section>

    <?php else : ?>
    <section class="card">
        <div class="card__body stack">
            <div class="cluster">
                <h2 class="card__title"><?= $this->e($state['name']) ?></h2>
                <span class="badge badge--neutral"><?= $this->e($state['site']) ?></span>
                <?php if ($dry) : ?>
                <span class="badge badge--warning"><?= $this->t('Dry run') ?></span>
                <?php endif; ?>
                <?php if ($finished) : ?>
                <span class="badge badge--success"><?= $this->t('Done') ?></span>
                <?php endif; ?>
            </div>
            <?php if ($choosing) : ?>
            <?= $this->insert('admin/import-users', ['roster' => $state['roster'], 'roles' => $roles, 'entra' => $entra]) ?>
            <?php elseif (!$finished) : ?>
            <progress class="progress" max="<?= count($steps) - 1 ?>" value="<?= (int) array_search($state['step'], $steps, true) ?>" data-import-progress></progress>
            <p class="text-sm" data-import-status aria-live="polite"><?= $this->e($labels[$state['step']] ?? '') ?></p>
            <div class="alert alert--danger" role="alert" data-import-error hidden><?= $this->icon('x-circle') ?><div><p class="alert__text"></p></div></div>
            <?php endif; ?>
            <?php if (!$choosing) : ?>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th scope="col"></th>
                            <th scope="col"><?= $this->t('New') ?></th>
                            <th scope="col"><?= $this->t('Updated') ?></th>
                            <th scope="col"><?= $this->t('Skipped') ?></th>
                        </tr>
                    </thead>
                    <tbody data-import-counts>
                        <?php foreach (array_unique(['category', 'tag', 'media', 'page', 'post', 'part', 'menu', ...array_keys($state['counts'])]) as $kind) : ?>
                        <?php $count = $state['counts'][$kind] ?? ['created' => 0, 'updated' => 0, 'skipped' => 0]; ?>
                        <tr data-kind="<?= $kind ?>">
                            <th scope="row"><?= $this->e($labels[$kind] ?? $kind) ?><?= isset($state['totals'][$kind]) ? ' <span class="text-sm">/ ' . (int) $state['totals'][$kind] . '</span>' : '' ?></th>
                            <td data-count="created"><?= (int) $count['created'] ?></td>
                            <td data-count="updated"><?= (int) $count['updated'] ?></td>
                            <td data-count="skipped"><?= (int) $count['skipped'] ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
            <?php $widgets = $state['widgets'] ?? []; arsort($widgets); ?>
            <?php if ($finished && $widgets !== []) : ?>
            <h3 class="card__title"><?= $this->t('Widgets not converted yet') ?></h3>
            <div class="table-wrap">
                <table class="table">
                    <tbody>
                        <?php foreach ($widgets as $widget => $count) : ?>
                        <tr><td><code><?= $this->e((string) $widget) ?></code></td><td><?= (int) $count ?></td></tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
            <?php if ($finished && ($state['items'] ?? []) !== []) : ?>
            <h3 class="card__title"><?= $this->t('Would come in') ?></h3>
            <div class="table-wrap">
                <table class="table">
                    <tbody>
                        <?php foreach ($state['items'] as $item) : ?>
                        <tr>
                            <td><?= $this->e($labels[$item['kind']] ?? $item['kind']) ?></td>
                            <td><?= $this->e($item['title'] !== '' ? $item['title'] : '#' . $item['id']) ?></td>
                            <td><?= $this->e($what[$item['what']] ?? '') ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
            <?php if ($finished && ($state['scripts'] ?? []) !== []) : ?>
            <h3 class="card__title"><?= $this->t('Page scripts') ?></h3>
            <ul class="stack import-scripts">
                <?php foreach ($state['scripts'] as $index => $script) : ?>
                <li class="import-scripts__item stack">
                    <div class="cluster">
                        <span class="table__primary"><?= $this->e($script['title'] !== '' ? $script['title'] : $places[$script['where']]) ?></span>
                        <?php foreach ($script['tools'] as $found) : ?>
                        <?php $shown = $found['tool'] === 'matomo' ? str_replace(['https://', '/ '], ['', ' · '], $found['id']) : $found['id']; ?>
                        <span class="badge badge--accent"><?= $this->e($tools[$found['tool']]) ?> <?= $this->e($shown) ?></span>
                        <span class="badge badge--neutral"><?= $this->e($categories[ImportScripts::CATEGORY[$found['tool']]]) ?></span>
                        <?php endforeach; ?>
                        <?php if ($script['tools'] === []) : ?>
                        <span class="badge badge--warning"><?= $this->t('Unknown code') ?></span>
                        <?php endif; ?>
                    </div>
                    <code class="import-scripts__code"><?= $this->e($script['excerpt']) ?></code>
                    <?php if ($script['done'] !== null) : ?>
                    <span class="badge <?= $script['done'] === 'added' ? 'badge--success' : 'badge--neutral' ?>"><?= $script['done'] === 'added' ? $this->t('Added') : $this->t('Left out') ?></span>
                    <?php elseif (!$dry) : ?>
                    <form class="form-actions" method="post" action="<?= $this->url('/admin/import/scripts/' . $index) ?>">
                        <?= $this->insert('partials/csrf') ?>
                        <?php if (ImportScripts::addable($script)) : ?>
                        <button class="button button--primary" type="submit" name="do" value="add"><?= $this->t('Add') ?></button>
                        <?php elseif ($html && ImportScripts::codeable($script)) : ?>
                        <button class="button button--primary" type="submit" name="do" value="code"><?= $this->t('Add as own code') ?></button>
                        <?php else : ?>
                        <span class="badge badge--neutral" title="<?= $this->t('Lumos loads only Google Analytics, Tag Manager and the Meta pixel.') ?>"><?= $this->t('Cannot be added') ?></span>
                        <?php endif; ?>
                        <button class="button button--secondary" type="submit" name="do" value="leave"><?= $this->t('Leave out') ?></button>
                    </form>
                    <?php endif; ?>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
            <?php if ($finished && $state['problems'] !== []) : ?>
            <h3 class="card__title"><?= $this->t('Not imported') ?></h3>
            <div class="table-wrap">
                <table class="table">
                    <tbody>
                        <?php foreach ($state['problems'] as $problem) : ?>
                        <tr>
                            <td><?= $this->e($labels[$problem['kind']] ?? $problem['kind']) ?></td>
                            <td><?= $this->e($problem['title'] !== '' ? $problem['title'] : '#' . $problem['id']) ?></td>
                            <td><?= $this->e($t->t($problem['reason'])) ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
            <form<?= $choosing ? ' class="form-actions"' : '' ?> method="post" action="<?= $this->url('/admin/import/clear') ?>"
                <?= $finished || $dry ? '' : 'data-confirm="' . $this->t('Stop the import? What came in so far stays.') . '"' ?>>
                <?= $this->insert('partials/csrf') ?>
                <?php if ($choosing) : ?>
                <button class="button button--primary" type="submit" form="import-users"><?= $this->icon('arrow-down-tray') ?> <?= $this->t('Continue') ?></button>
                <?php endif; ?>
                <button class="button <?= $finished ? 'button--secondary' : 'button--ghost' ?>" type="submit">
                    <?= $finished ? ($dry ? $this->t('Close') : $this->t('Import again')) : $this->t('Stop') ?>
                </button>
            </form>
        </div>
    </section>
    <?php if (!$finished && !$choosing) : ?>
    <script type="application/json" id="import-config"><?= json_encode([
        'step' => $this->url('/admin/import/step'),
        'steps' => $steps,
        'labels' => $labels,
        'strings' => ['retry' => $t->t('Try again'), 'waiting' => $t->t('The site does not answer. Trying again in %d s.')],
    ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) ?></script>
    <script src="<?= $this->asset('assets/import.js') ?>" defer></script>
    <?php endif; ?>
    <?php endif; ?>
</div>

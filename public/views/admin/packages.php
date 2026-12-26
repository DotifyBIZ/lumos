<?php

declare(strict_types=1);

/**
 * The running version with its newest release, the release before to go back to, and a zip to upload: a module,
 * a theme or a Lumos release.
 *
 * @var \Dotify\Lumos\View $this
 * @var string $version
 * @var string|null $latest a newer release found by the last check
 * @var string|null $previous the release before, kept
 * @var bool $back whether the database is as it was before the update
 * @var mixed $files the last file check (App::checkFiles), or null
 * @var bool $automatic whether Lumos updates itself (AutoUpdate)
 * @var bool $nox whether Nox manages the site, and so its updates
 * @var mixed $last the last automatic update (AutoUpdate::LAST), or null
 */
$this->layout('admin/layout', ['title' => $this->translator()->t('Packages')]);
$differ = [];
if (is_array($files)) {
    foreach (['changed' => 'Changed', 'missing' => 'Missing', 'added' => 'Added'] as $key => $label) {
        if (is_array($files[$key] ?? null) && $files[$key] !== []) {
            $differ[$label] = $files[$key];
        }
    }
}
?>
<header class="page__header">
    <div>
        <h1 class="page__title"><?= $this->t('Packages') ?></h1>
    </div>
</header>
<div class="page__body stack">
    <section class="card">
        <div class="card__body stack">
            <div class="cluster">
                <p><?= $this->t('Lumos %s', $version) ?></p>
                <?php if ($nox) : ?>
                <?php elseif ($latest !== null) : ?>
                <a class="button button--primary" href="<?= $this->url('/admin/update') ?>"><?= $this->t('Update to %s', $latest) ?></a>
                <?php else : ?>
                <form method="post" action="<?= $this->url('/admin/packages/check') ?>">
                    <?= $this->insert('partials/csrf') ?>
                    <button class="button button--secondary" type="submit"><?= $this->icon('arrow-path') ?> <?= $this->t('Check for updates') ?></button>
                </form>
                <?php endif; ?>
                <?php if ($previous !== null) : ?>
                <form method="post" action="<?= $this->url('/admin/packages/back') ?>"
                    data-confirm="<?= $this->t('Go back to Lumos %s?', $previous) ?>">
                    <?= $this->insert('partials/csrf') ?>
                    <button class="button button--ghost" type="submit"<?= $back ? '' : ' disabled title="'
                        . $this->t('The database has changed: restore the backup made before the update') . '"' ?>><?=
                        $this->icon('arrow-uturn-left') ?> <?= $this->t('Go back to %s', $previous) ?></button>
                </form>
                <?php endif; ?>
            </div>
            <?php if ($nox) : ?>
            <p class="muted"><?= $this->t('Nox updates this site.') ?></p>
            <?php else : ?>
            <form class="cluster" method="post" action="<?= $this->url('/admin/packages/automatic') ?>">
                <?= $this->insert('partials/csrf') ?>
                <input type="hidden" name="automatic" value="">
                <label class="check">
                    <input class="switch" type="checkbox" name="automatic" value="1" data-autosubmit<?= $automatic ? ' checked' : '' ?>>
                    <span><?= $this->t('Update automatically') ?></span>
                </label>
                <noscript><button class="button button--secondary button--small" type="submit"><?= $this->t('Save') ?></button></noscript>
            </form>
            <?php endif; ?>
            <?php if (is_array($last) && is_string($last['version'] ?? null) && is_string($last['at'] ?? null)) : ?>
            <p class="text-sm"><?= ($last['ok'] ?? false) === true
                ? $this->t('Lumos updated itself to %s on %s.', $last['version'], $this->date($last['at']))
                : $this->t('The automatic update to %s failed on %s: %s', $last['version'], $this->date($last['at']), $this->t((string) ($last['reason'] ?? ''))) ?></p>
            <?php endif; ?>
            <form class="form" method="post" action="<?= $this->url('/admin/packages') ?>" enctype="multipart/form-data"
                data-confirm="<?= $this->t('Put this package in place? A release is installed after a backup.') ?>">
                <?= $this->insert('partials/csrf') ?>
                <div class="cluster">
                    <?= $this->insert('partials/file-pick', ['id' => 'package', 'name' => 'package', 'label' => $this->translator()->t('Choose a file'), 'accept' => '.zip,application/zip']) ?>
                    <button class="button button--primary" type="submit"><?= $this->icon('arrow-up-tray') ?> <?= $this->t('Upload') ?></button>
                </div>
            </form>
        </div>
    </section>
    <section class="card">
        <div class="card__body stack">
            <h2 class="card__title"><?= $this->t('Files') ?></h2>
            <div class="cluster">
                <p><?php if (!is_array($files) || !is_string($files['at'] ?? null)) : ?>
                    <?= $this->t('The files have not been checked yet.') ?>
                <?php elseif ($differ === []) : ?>
                    <span class="badge badge--success"><?= $this->icon('shield-check', 'icon icon--sm') ?> <?= $this->t('As released') ?></span>
                    <?= $this->t('Checked %s', $this->date($files['at'])) ?>
                <?php else : ?>
                    <span class="badge badge--danger"><?= $this->icon('exclamation-triangle', 'icon icon--sm') ?> <?= $this->t('Not as released') ?></span>
                    <?= $this->t('Checked %s', $this->date($files['at'])) ?>
                <?php endif; ?></p>
                <form method="post" action="<?= $this->url('/admin/packages/files') ?>">
                    <?= $this->insert('partials/csrf') ?>
                    <button class="button button--secondary" type="submit"><?= $this->icon('shield-check') ?> <?= $this->t('Check the files') ?></button>
                </form>
            </div>
            <?php foreach ($differ as $label => $paths) : ?>
            <div class="stack stack--sm">
                <p class="field__label"><?= $this->t($label) ?></p>
                <ul class="text-sm">
                    <?php foreach ($paths as $path) : ?>
                    <li><code><?= $this->e(is_string($path) ? $path : '') ?></code></li>
                    <?php endforeach; ?>
                </ul>
            </div>
            <?php endforeach; ?>
        </div>
    </section>
</div>

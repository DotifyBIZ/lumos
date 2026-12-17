<?php

declare(strict_types=1);

/**
 * The running version, and a zip to upload: a module, a theme or a Lumos release.
 *
 * @var \Dotify\Lumos\View $this
 * @var string $version
 */
$this->layout('admin/layout', ['title' => $this->translator()->t('Packages')]);
?>
<header class="page__header">
    <div>
        <h1 class="page__title"><?= $this->t('Packages') ?></h1>
    </div>
</header>
<div class="page__body stack">
    <section class="card">
        <form class="card__body form" method="post" action="<?= $this->url('/admin/packages') ?>" enctype="multipart/form-data"
            data-confirm="<?= $this->t('Put this package in place? A release is installed after a backup.') ?>">
            <?= $this->insert('partials/csrf') ?>
            <p><?= $this->t('Lumos %s', $version) ?></p>
            <div class="input-group">
                <input class="input" type="file" name="package" accept=".zip,application/zip" required
                    aria-label="<?= $this->t('A module, theme or Lumos release as a zip') ?>">
                <button class="button button--primary" type="submit"><?= $this->icon('arrow-up-tray') ?> <?= $this->t('Upload') ?></button>
            </div>
        </form>
    </section>
</div>

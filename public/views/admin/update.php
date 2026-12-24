<?php

declare(strict_types=1);

/**
 * An update of Lumos as its steps, which assets/update.js runs one request each; or a database change that failed,
 * to try again.
 *
 * @var \Dotify\Lumos\View $this
 * @var string $version the running version
 * @var string|null $latest the release to update to
 * @var string|null $failed the error of the database change that failed, when there is no release to update to
 * @var bool $run whether the owner just started the update
 */
$t = $this->translator();
$this->layout('admin/layout', ['title' => $t->t('Update Lumos')]);
$steps = [
    'backup' => $t->t('Backing up the site'),
    'download' => $t->t('Downloading Lumos %s', (string) $latest),
    'install' => $t->t('Installing'),
    'database' => $t->t('Updating the database'),
    'done' => $t->t('Done'),
];
if ($failed !== null) {
    $steps = array_slice($steps, 3);
}
?>
<header class="page__header">
    <div>
        <h1 class="page__title"><?= $this->t('Update Lumos') ?></h1>
    </div>
</header>
<div class="page__body">
    <section class="card update" data-update>
        <div class="card__body update__body">
            <p class="update__versions">
                <span><?= $this->t('Lumos %s', $version) ?></span>
                <?php if ($latest !== null) : ?>
                <?= $this->icon('arrow-right') ?> <strong><?= $this->e($latest) ?></strong>
                <?php endif; ?>
            </p>
            <ol class="step-list" aria-label="<?= $this->t('Update Lumos') ?>">
                <?php foreach ($steps as $key => $label) : ?>
                <li class="step-list__item<?= $failed !== null && $key === 'database' ? ' step-list__item--failed' : '' ?>" data-step="<?= $key ?>">
                    <span class="step-list__mark" aria-hidden="true"></span>
                    <span><?= $this->e($label) ?></span>
                </li>
                <?php endforeach; ?>
            </ol>
            <p class="visually-hidden" aria-live="polite" data-update-status></p>
            <div class="alert alert--danger" role="alert" data-update-error<?= $failed === null ? ' hidden' : '' ?>>
                <?= $this->icon('exclamation-triangle') ?>
                <div class="stack stack--sm">
                    <p class="alert__title" data-update-reason><?= $this->t('A database change failed.') ?></p>
                    <p class="alert__text" data-update-kept hidden><?= $this->t('The site still runs on Lumos %s.', $version) ?></p>
                    <p class="alert__text" data-update-retrying><?= $this->t('Lumos tries it again on its own.') ?></p>
                    <p class="text-sm"><code class="code update__detail" data-update-detail><?= $this->e($failed ?? '') ?></code></p>
                    <p><button class="button button--secondary button--small" type="button" data-update-again><?=
                        $this->icon('arrow-path') ?> <?= $this->t('Try again') ?></button></p>
                </div>
            </div>
            <div class="update__done" data-update-done hidden>
                <p class="update__result"><?= $this->icon('check-circle', 'icon icon--lg') ?> <span data-update-version></span></p>
                <a class="button button--primary" href="<?= $this->url('/admin') ?>"><?= $this->t('Dashboard') ?></a>
            </div>
            <?php if ($latest !== null) : ?>
            <form method="post" action="<?= $this->url('/admin/update') ?>" data-update-start<?= $run ? ' hidden' : '' ?>>
                <?= $this->insert('partials/csrf') ?>
                <button class="button button--primary" type="submit"><?= $this->t('Update to %s', $latest) ?></button>
            </form>
            <?php endif; ?>
        </div>
    </section>
</div>
<script type="application/json" id="update-config"><?= json_encode([
    'url' => $this->url('/admin/update'),
    'run' => $run,
    'installed' => $t->t('Lumos %s is in place.', '%s'),
    'unanswered' => $t->t('The site does not answer. Try again in a moment.'),
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) ?></script>
<script src="<?= $this->asset('assets/update.js') ?>" defer></script>

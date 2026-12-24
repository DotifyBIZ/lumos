<?php

declare(strict_types=1);

/**
 * The last look before a theme part is deleted: where a synced section is placed, so the person knows what loses it.
 *
 * @var \Dotify\Lumos\View $this
 * @var \Dotify\Lumos\Content\Entry $entry
 * @var list<array{string, string, string}> $uses kind, title and admin address of each place
 */
$this->layout('admin/layout', ['title' => $this->translator()->t('Delete %s? This cannot be undone.', $entry->title)]);
?>
<header class="page__header">
    <div>
        <p class="text-sm"><a href="<?= $this->url('/admin/theme-parts/' . $entry->id) ?>"><?= $this->icon('arrow-left', 'icon icon--sm') ?> <?= $this->e($entry->title) ?></a></p>
        <h1 class="page__title"><?= $this->t('Delete %s? This cannot be undone.', $entry->title) ?></h1>
    </div>
</header>
<section class="card">
    <?php if ($uses !== []) : ?>
    <div class="card__body stack">
        <h2><?= $this->t('Used in') ?></h2>
        <ul class="stack">
            <?php foreach ($uses as [$kind, $title, $href]) : ?>
            <li><a href="<?= $this->url($href) ?>"><?= $this->e($title) ?></a> <span class="muted"><?= $this->e($kind) ?></span></li>
            <?php endforeach; ?>
        </ul>
    </div>
    <?php endif; ?>
    <form class="card__footer cluster" method="post" action="<?= $this->url('/admin/theme-parts/' . $entry->id . '/delete') ?>">
        <?= $this->insert('partials/csrf') ?>
        <a class="button button--ghost" href="<?= $this->url('/admin/theme-parts/' . $entry->id) ?>"><?= $this->t('Cancel') ?></a>
        <button class="button button--danger" type="submit"><?= $this->icon('trash', 'icon icon--sm') ?> <?= $this->t('Delete') ?></button>
    </form>
</section>

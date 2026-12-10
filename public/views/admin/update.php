<?php

declare(strict_types=1);

/**
 * The database changes a Lumos update brings, in plain words, and the button that makes them.
 *
 * @var \Dotify\Lumos\View $this
 * @var list<string> $changes already translated
 */
$this->layout('admin/layout', ['title' => $this->translator()->t('Update the database')]);
?>
<header class="page__header">
    <div>
        <h1 class="page__title"><?= $this->t('Update the database') ?></h1>
        <p class="page__subtitle"><?= $this->t('Lumos was updated. Before you carry on, its database needs these changes:') ?></p>
    </div>
</header>
<div class="page__body">
    <section class="card">
        <form class="card__body form" method="post" action="<?= $this->url('/admin/update') ?>">
            <?= $this->insert('partials/csrf') ?>
            <ul class="stack stack--sm">
                <?php foreach ($changes as $change) : ?>
                <li><?= $this->e($change) ?></li>
                <?php endforeach; ?>
            </ul>
            <p class="muted"><?= $this->t('It takes a moment. Make a backup of the database first if you can.') ?></p>
            <div class="form-actions">
                <button class="button button--primary" type="submit"><?= $this->t('Update the database') ?></button>
            </div>
        </form>
    </section>
</div>

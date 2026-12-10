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
            <div class="form-actions">
                <button class="button button--primary" type="submit" title="<?= $this->t('Back up the database first') ?>"><?= $this->t('Update the database') ?></button>
            </div>
        </form>
    </section>
</div>

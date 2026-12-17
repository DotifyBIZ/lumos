<?php

declare(strict_types=1);

/**
 * The calculators, and the form for a new one.
 *
 * @var \Dotify\Lumos\View $this
 * @var list<array{id: int, name: string}> $calculators
 * @var array<string, string> $errors already translated
 */
$this->layout('admin/layout', ['title' => $this->translator()->t('Calculators')]);
?>
<header class="page__header">
    <div>
        <h1 class="page__title"><?= $this->t('Calculators') ?></h1>
    </div>
</header>
<div class="page__body stack">
    <?php if ($calculators !== []) : ?>
    <div class="table-wrap">
        <table class="table">
            <thead>
                <tr><th scope="col"><?= $this->t('Calculator') ?></th></tr>
            </thead>
            <tbody>
                <?php foreach ($calculators as $calculator) : ?>
                <tr><td><a class="table__primary" href="<?= $this->url('/admin/calculators/' . $calculator['id']) ?>"><?= $this->e($calculator['name']) ?></a></td></tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
    <section class="card">
        <form class="card__body form" method="post" action="<?= $this->url('/admin/calculators') ?>">
            <?= $this->insert('partials/csrf') ?>
            <h2 class="card__title"><?= $this->t('New calculator') ?></h2>
            <div class="field">
                <label class="field__label" for="name"><?= $this->t('Calculator name') ?></label>
                <input class="input" id="name" name="name" required maxlength="80" autocomplete="off"<?=
                    isset($errors['name']) ? ' aria-invalid="true" aria-describedby="name-error"' : '' ?>>
                <?= $this->insert('partials/error', ['message' => $errors['name'] ?? null, 'id' => 'name-error']) ?>
            </div>
            <div class="form-actions">
                <button class="button button--primary" type="submit"><?= $this->t('Add') ?></button>
            </div>
        </form>
    </section>
</div>

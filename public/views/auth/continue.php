<?php

declare(strict_types=1);

/**
 * The change that was waiting for the confirmation, offered again.
 *
 * @var \Dotify\Lumos\View $this
 * @var string $path
 * @var list<array{string, string}> $fields
 */
$this->layout('auth/layout', ['title' => $this->translator()->t('Confirmed')]);
?>
<section class="auth__card" aria-labelledby="continue-title">
    <div class="stack stack--sm">
        <h1 class="auth__title" id="continue-title"><?= $this->t('Confirmed') ?></h1>
        <p class="auth__text"><?= $this->t('Thank you. Continue to make the change you started.') ?></p>
    </div>
    <form class="form" method="post" action="<?= $this->url($path) ?>">
        <?= $this->insert('partials/csrf') ?>
        <?php foreach ($fields as [$name, $value]) : ?>
        <input type="hidden" name="<?= $this->e($name) ?>" value="<?= $this->e($value) ?>">
        <?php endforeach; ?>
        <button class="button button--primary button--block" type="submit"><?= $this->t('Continue') ?></button>
        <a class="text-sm" href="<?= $this->url('/admin') ?>"><?= $this->t('Cancel') ?></a>
    </form>
</section>

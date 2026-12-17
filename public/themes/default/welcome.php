<?php

declare(strict_types=1);

/**
 * Shown at the root until a front page is chosen.
 *
 * @var \Dotify\Lumos\View $this
 */
$this->layout('layout', ['title' => (string) $this->get('siteName')]);
?>
<article class="entry entry--centred">
    <h1 class="entry__title"><?= $this->t('Your site is ready') ?></h1>
    <p><?= $this->t('Sign in to add pages and choose the front page.') ?></p>
    <p class="button-row"><a class="button" href="<?= $this->url('/admin') ?>"><?= $this->t('Sign in') ?></a></p>
</article>

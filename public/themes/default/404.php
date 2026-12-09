<?php

declare(strict_types=1);

/** @var \Dotify\Lumos\View $this */
$this->layout('layout', ['title' => $this->translator()->t('Page not found')]);
?>
<article class="entry entry--centred">
    <h1 class="entry__title"><?= $this->t('Page not found') ?></h1>
    <p><?= $this->t('This page does not exist or has moved.') ?></p>
    <p class="button-row"><a class="button" href="<?= $this->url((string) $this->get('home')) ?>"><?= $this->t('Go to the home page') ?></a></p>
</article>

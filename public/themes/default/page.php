<?php

declare(strict_types=1);

/**
 * @var \Dotify\Lumos\View $this
 * @var \Dotify\Lumos\Content\Entry $entry
 * @var string $body the entry's layout, drawn
 */
$this->layout('layout', ['title' => $entry->title]);
?>
<article class="entry">
    <h1 class="entry__title"><?= $this->e($entry->title) ?></h1>
    <?= $body ?>
</article>

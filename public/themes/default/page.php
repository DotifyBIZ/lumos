<?php

declare(strict_types=1);

/**
 * A page: in the theme's column with its title, or, when it asks to be framed full width, as its layout alone,
 * as Elementor's Full Width and Canvas templates draw it. The title shows unless the page hides it.
 *
 * @var \Dotify\Lumos\View $this
 * @var \Dotify\Lumos\Content\Entry $entry
 * @var string $body the entry's layout, drawn
 */
$this->layout('layout', ['title' => $entry->title]);
?>
<?php if ($entry->frame === 'theme') : ?>
<article class="entry">
    <?php if ($entry->showTitle) : ?>
    <h1 class="entry__title"><?= $this->e($entry->title) ?></h1>
    <?php endif; ?>
    <?= $body ?>
</article>
<?php else : ?>
    <?php if ($entry->showTitle) : ?>
<h1 class="entry__title entry__title--full"><?= $this->e($entry->title) ?></h1>
    <?php endif; ?>
    <?= $body ?>
<?php endif; ?>

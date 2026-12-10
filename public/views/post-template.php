<?php

declare(strict_types=1);

/**
 * A post drawn by the post template, which places its title, text and other
 * parts itself. A theme may replace this file.
 *
 * @var \Dotify\Lumos\View $this
 * @var \Dotify\Lumos\Content\Entry $entry the post
 * @var string $body the template's layout, drawn
 */
$this->layout('layout', ['title' => $entry->title]);
?>
<?= $body ?>

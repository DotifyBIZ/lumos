<?php

declare(strict_types=1);

/**
 * @var \Dotify\Lumos\View $this
 * @var array{html: string, tag: string} $block html cleaned when saved
 */
$tag = in_array($block['tag'], \Dotify\Lumos\Content\Blocks::TAGS, true) ? $block['tag'] : 'h2';
?>
<<?= $tag ?> class="l-heading__title"><?= $block['html'] ?></<?= $tag ?>>

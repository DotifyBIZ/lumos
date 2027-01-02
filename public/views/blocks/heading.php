<?php

declare(strict_types=1);

/**
 * @var \Dotify\Lumos\View $this
 * @var array{html: string, tag: string} $block html cleaned when saved
 */
$tag = in_array($block['tag'], \Dotify\Lumos\Content\Blocks::TAGS, true) ? $block['tag'] : 'h2';
$text = \Dotify\Lumos\Content\Blocks::sourceText($block, $this->get('post'), ($lumos = $this->get('app')) instanceof \Dotify\Lumos\App ? $lumos->settings() : null);
?>
<<?= $tag ?> class="l-heading__title"><?= $text !== '' ? $this->e($text) : $block['html'] ?></<?= $tag ?>>

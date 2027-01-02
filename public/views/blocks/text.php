<?php

declare(strict_types=1);

/**
 * @var \Dotify\Lumos\View $this
 * @var array{html: string} $block cleaned when saved
 */
$text = \Dotify\Lumos\Content\Blocks::sourceText($block, $this->get('post'), ($lumos = $this->get('app')) instanceof \Dotify\Lumos\App ? $lumos->settings() : null);
?>
<?= $text !== '' ? $this->e($text) : $block['html'] ?>

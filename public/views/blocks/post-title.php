<?php

declare(strict_types=1);

/**
 * The title of the post the view shares, in a post template.
 *
 * @var \Dotify\Lumos\View $this
 * @var array{tag: string} $block
 */
$post = $this->get('post');
if (!$post instanceof \Dotify\Lumos\Content\Entry) {
    return;
}
$tag = in_array($block['tag'], \Dotify\Lumos\Content\Blocks::TAGS, true) ? $block['tag'] : 'h1';
?>
<<?= $tag ?> class="l-post-title__title"><?= $this->e($post->title) ?></<?= $tag ?>>

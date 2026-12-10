<?php

declare(strict_types=1);

/**
 * The publishing date of the post the view shares, in a post template.
 *
 * @var \Dotify\Lumos\View $this
 */
$post = $this->get('post');
if (!$post instanceof \Dotify\Lumos\Content\Entry || $post->publishedAt === null) {
    return;
}
?>
<time datetime="<?= $this->e(str_replace(' ', 'T', $post->publishedAt)) ?>Z"><?= $this->date($post->publishedAt, 'j.m.Y') ?></time>

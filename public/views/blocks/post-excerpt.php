<?php

declare(strict_types=1);

/**
 * The summary of the post the view shares, in a post template; nothing when it has none.
 *
 * @var \Dotify\Lumos\View $this
 */
$post = $this->get('post');
if (!$post instanceof \Dotify\Lumos\Content\Entry) {
    return;
}
?>
<?= $this->e($post->excerpt) ?>

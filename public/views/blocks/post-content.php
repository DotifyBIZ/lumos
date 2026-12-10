<?php

declare(strict_types=1);

/**
 * The text of the post the view shares, in a post template: the article
 * editor keeps it as one text block, printed as it is.
 *
 * @var \Dotify\Lumos\View $this
 */
$post = $this->get('post');
if (!$post instanceof \Dotify\Lumos\Content\Entry) {
    return;
}
?>
<div class="l-text"><?= \Dotify\Lumos\Content\Layout::onlyText($post->body) ?? '' ?></div>

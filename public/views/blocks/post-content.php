<?php

declare(strict_types=1);

/**
 * The text of the post the view shares, in a post template: the article
 * editor keeps it as one text block, printed as it is. A post built as a
 * layout comes drawn whole (postBody, SiteController).
 *
 * @var \Dotify\Lumos\View $this
 */
$post = $this->get('post');
if (!$post instanceof \Dotify\Lumos\Content\Entry) {
    return;
}
$body = $this->get('postBody');
if (is_string($body)) {
    echo '<!--l-content-->', $body, '<!--/l-content-->';

    return;
}
?>
<!--l-content--><div class="l-text"><?= \Dotify\Lumos\Content\Layout::onlyText($post->body) ?? '' ?></div><!--/l-content-->

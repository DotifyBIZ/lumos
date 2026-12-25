<?php

declare(strict_types=1);

/**
 * The main image of the post the view shares, in a post template.
 *
 * @var \Dotify\Lumos\View $this
 * @var bool $lazy
 */
$post = $this->get('post');
/** @var \Dotify\Lumos\App $app */
$app = $this->get('app');
$image = $post instanceof \Dotify\Lumos\Content\Entry && $post->imageId !== null ? $app->media()->image($post->imageId) : null;
if ($image === null) {
    return;
}
?>
<img class="l-post-image__img" src="<?= $this->url($image['src']) ?>"<?= $this->srcset($post->imageId) ?> alt=""<?= $image['width'] !== null
    ? ' width="' . $image['width'] . '" height="' . $image['height'] . '"' : '' ?><?= $lazy ? ' loading="lazy"' : '' ?> decoding="async">

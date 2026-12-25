<?php

declare(strict_types=1);

use Dotify\Lumos\Content\Icons;

/**
 * A YouTube video: its poster and a play button. YouTube loads only when the visitor plays it (video.js); without
 * the script, the button opens the video on YouTube.
 *
 * @var \Dotify\Lumos\View $this
 * @var array{youtube: string, start: int, media: int|null, src?: string, width?: int|null, height?: int|null, alt: string} $block
 * @var bool $lazy below the first section: the browser loads the poster when it comes near
 */
if ($block['youtube'] === '') {
    return;
}
// The id is checked when saved: letters, digits, - and _ only.
$embed = 'https://www.youtube-nocookie.com/embed/' . $block['youtube'] . '?autoplay=1&amp;start=' . $block['start'];
?>
<div class="l-video__frame">
    <?php if (isset($block['src'])) : ?>
    <img class="l-video__poster" src="<?= $this->url($block['src']) ?>"<?= $this->srcset($block['media']) ?> alt="<?= $this->e($block['alt']) ?>"<?= isset($block['width'], $block['height']) ? ' width="' . $block['width'] . '" height="' . $block['height'] . '"' : '' ?><?= $lazy ? ' loading="lazy"' : '' ?> decoding="async">
    <?php endif; ?>
    <a class="l-video__play" href="https://www.youtube.com/watch?v=<?= $block['youtube'] ?>&amp;t=<?= $block['start'] ?>s" data-l-video="<?= $embed ?>" aria-label="<?= $this->t('Play the video') ?>"><?= Icons::svg('play-solid') ?></a>
</div>

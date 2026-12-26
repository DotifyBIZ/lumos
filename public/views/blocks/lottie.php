<?php

declare(strict_types=1);

use Dotify\Lumos\Content\Icons;

/**
 * A Lottie animation, drawn by lottie.js. The empty box keeps the animation's shape, so the page does not jump when
 * it loads; a label makes it an image with a text alternative, no label a decoration. A looping animation of more
 * than five seconds gets a pause button (lottie.js shows it).
 *
 * @var \Dotify\Lumos\View $this
 * @var array{media: int|null, src: string|null, width: int|null, height: int|null, loop: bool, label: string} $block
 * @var bool $lazy below the first section
 */
if ($block['src'] === null || $block['width'] === null || $block['height'] === null) {
    return;
}
$label = $block['label'] === '' ? 'aria-hidden="true"' : 'role="img" aria-label="' . $this->e($block['label']) . '"';
?>
<div class="l-lottie" data-l-src="<?= $this->url($block['src']) ?>" data-l-loop="<?= $block['loop'] ? '1' : '0' ?>">
    <div class="l-lottie__stage" <?= $label ?>>
        <svg class="l-lottie__size" width="<?= $block['width'] ?>" height="<?= $block['height'] ?>" viewBox="0 0 <?= $block['width'] ?> <?= $block['height'] ?>" aria-hidden="true"></svg>
    </div>
    <?php if ($block['loop']) : ?>
    <button class="l-lottie__pause" type="button" aria-label="<?= $this->t('Pause the animation') ?>"
        data-l-play="<?= $this->t('Play the animation') ?>" hidden><?= Icons::html('pause-solid', $this) ?><?= Icons::html('play-solid', $this) ?></button>
    <?php endif; ?>
</div>

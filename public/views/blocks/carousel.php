<?php

declare(strict_types=1);

use Dotify\Lumos\Content\Icons;

/**
 * Images in a row that slides: by swiping or scrolling on its own, and with carousel.js by its arrows, its dots and
 * on its own every so often, unless the visitor asks for less motion.
 *
 * @var \Dotify\Lumos\View $this
 * @var array{images: list<array{media: int, src: string, width: int|null, height: int|null, alt: string, url: string, caption: string}>, arrows: bool,
 *            dots: bool, autoplay: bool, delay: int, loop: bool} $block cleaned when saved; slides saved before they had a link or a caption lack them
 * @var bool $lazy below the first section: the browser loads it when it comes near
 */
if ($block['images'] === []) {
    return;
}
$options = ['autoplay' => $block['autoplay'], 'delay' => $block['delay'], 'loop' => $block['loop']];
?>
<div class="l-carousel__box" data-l-carousel="<?= $this->e((string) json_encode($options)) ?>">
    <div class="l-carousel__track" tabindex="0">
        <?php foreach ($block['images'] as $image) : ?>
        <?php $link = $image['url'] ?? ''; ?>
        <div class="l-carousel__slide"><?= $link === '' ? '' : '<a class="l-carousel__link" href="' . $this->e($link) . '">' ?><img class="l-carousel__img" src="<?= $this->url($image['src']) ?>"<?= $this->srcset($image['media'], '(min-width: 768px) 50vw, 100vw') ?> alt="<?= $this->e($image['alt']) ?>"
            <?= isset($image['width'], $image['height']) ? 'width="' . $image['width'] . '" height="' . $image['height'] . '"' : '' ?>
            <?= trim($this->loading($lazy)) ?> decoding="async"><?= $link === '' ? '' : '</a>' ?>
            <?php if (($image['caption'] ?? '') !== '') : ?><p class="l-carousel__caption"><?= $this->e($image['caption']) ?></p><?php endif; ?></div>
        <?php endforeach; ?>
    </div>
    <?php if ($block['arrows']) : ?>
    <button class="l-carousel__arrow l-carousel__arrow--previous" type="button" data-l-step="-1" aria-label="<?= $this->t('Previous image') ?>"
        hidden><?= Icons::html('chevron-left', $this) ?></button>
    <button class="l-carousel__arrow l-carousel__arrow--next" type="button" data-l-step="1" aria-label="<?= $this->t('Next image') ?>"
        hidden><?= Icons::html('chevron-right', $this) ?></button>
    <?php endif; ?>
    <?php if ($block['autoplay']) : ?>
    <button class="l-carousel__pause" type="button" aria-label="<?= $this->t('Pause the slideshow') ?>"
        data-l-play="<?= $this->t('Play the slideshow') ?>" hidden><?= Icons::html('pause-solid', $this) ?><?= Icons::html('play-solid', $this) ?></button>
    <?php endif; ?>
    <?php if ($block['dots']) : ?>
    <div class="l-carousel__dots" data-l-label="<?= $this->t('Image') ?>" hidden></div>
    <?php endif; ?>
</div>

<?php

declare(strict_types=1);

use Dotify\Lumos\Content\Icons;

/**
 * Images in a grid, cropped alike. With the lightbox, each links to its file and gallery.js shows it large.
 *
 * @var \Dotify\Lumos\View $this
 * @var array{images: list<array{media: int, src: string, width: int|null, height: int|null, alt: string}>, lightbox: bool} $block
 * @var bool $lazy below the first section: the browser loads it when it comes near
 */
if ($block['images'] === []) {
    return;
}
?>
<div class="l-gallery__grid"<?php if ($block['lightbox']) : ?> data-l-lightbox data-l-close="<?= $this->t('Close') ?>"
    data-l-previous="<?= $this->t('Previous image') ?>" data-l-next="<?= $this->t('Next image') ?>"<?php endif; ?>>
    <?php foreach ($block['images'] as $image) :
        $img = '<img class="l-gallery__img" src="' . $this->url($image['src']) . '"' . $this->srcset($image['media'], '(min-width: 768px) 50vw, 100vw')
            . ' alt="' . $this->e($image['alt']) . '"'
            . (isset($image['width'], $image['height']) ? ' width="' . $image['width'] . '" height="' . $image['height'] . '"' : '')
            . ($lazy ? ' loading="lazy"' : '') . ' decoding="async">';
        ?>
        <?php if ($block['lightbox']) : ?>
    <a class="l-gallery__item" href="<?= $this->url($image['src']) ?>"><?= $img ?></a>
        <?php else : ?>
    <span class="l-gallery__item"><?= $img ?></span>
        <?php endif; ?>
    <?php endforeach; ?>
    <?php if ($block['lightbox']) : ?>
    <template><?= Icons::html('chevron-left', $this) ?><?= Icons::html('chevron-right', $this) ?><?= Icons::html('x-mark', $this) ?></template>
    <?php endif; ?>
</div>

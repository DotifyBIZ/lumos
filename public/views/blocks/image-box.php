<?php

declare(strict_types=1);

/**
 * An image with a title and a text, the image above them or beside them. With a url, the title is the link;
 * the image links there too, but only for the mouse, as the title already says where.
 *
 * @var \Dotify\Lumos\View $this
 * @var array{media: int|null, src?: string, width?: int|null, height?: int|null, alt: string, url: string, title: string,
 *            text: string, tag: string, position: string} $block
 */
$href = $this->e($block['url']);
$image = !isset($block['src']) ? '' : '<img class="l-image-box__img" src="' . $this->url($block['src']) . '"' . $this->srcset($block['media'])
    . ' alt="' . $this->e($block['alt']) . '"'
    . (isset($block['width'], $block['height']) ? ' width="' . $block['width'] . '" height="' . $block['height'] . '"' : '')
    . $this->loading($lazy) . ' decoding="async">';
?>
<div class="l-image-box__box l-image-box__box--<?= $block['position'] ?>">
    <?php if ($image !== '') : ?>
        <?php if ($block['url'] === '') : ?>
    <span class="l-image-box__media"><?= $image ?></span>
        <?php else : ?>
    <a class="l-image-box__media" href="<?= $href ?>" tabindex="-1" aria-hidden="true"><?= $image ?></a>
        <?php endif; ?>
    <?php endif; ?>
    <div class="l-image-box__content">
        <?php if ($block['title'] !== '') : ?>
        <<?= $block['tag'] ?> class="l-image-box__title"><?= $block['url'] === '' ? $block['title'] : '<a href="' . $href . '">' . $block['title'] . '</a>' ?></<?= $block['tag'] ?>>
        <?php endif; ?>
        <?php if ($block['text'] !== '') : ?>
        <p class="l-image-box__text"><?= $block['text'] ?></p>
        <?php endif; ?>
    </div>
</div>

<?php

declare(strict_types=1);

/**
 * A call to action: an image above or beside a title, a text and a button, or, in the cover skin, under them. With
 * link set to box, the whole box is the link and its button only shows where it goes.
 *
 * @var \Dotify\Lumos\View $this
 * @var array{media: int|null, src?: string, width?: int|null, height?: int|null, alt: string, url: string, title: string,
 *            text: string, tag: string, position: string, button: string, link: string, skin: string, ribbon: string,
 *            zoom: bool} $block
 */
$box = $block['url'] !== '' && $block['link'] === 'box';
$href = ' href="' . $this->e($block['url']) . '"';
$classes = 'l-call-to-action__box l-call-to-action__box--' . $block['skin'] . ' l-call-to-action__box--' . $block['position']
    . ($block['zoom'] ? ' l-call-to-action__box--zoom' : '');
?>
<<?= $box ? 'a' : 'div' ?> class="<?= $classes ?>"<?= $box ? $href : '' ?>>
    <?php if (isset($block['src']) || $block['skin'] === 'cover') : ?>
    <div class="l-call-to-action__media">
        <?php if (isset($block['src'])) : ?>
        <img class="l-call-to-action__img" src="<?= $this->url($block['src']) ?>"<?= $this->srcset($block['media']) ?> alt="<?= $this->e($block['alt']) ?>"<?=
            isset($block['width'], $block['height']) ? ' width="' . $block['width'] . '" height="' . $block['height'] . '"' : '' ?><?= $this->loading($lazy) ?> decoding="async">
        <?php endif; ?>
        <?php if ($block['skin'] === 'cover') : ?>
        <div class="l-call-to-action__overlay"></div>
        <?php endif; ?>
    </div>
    <?php endif; ?>
    <div class="l-call-to-action__content">
        <?php if ($block['title'] !== '') : ?>
        <<?= $block['tag'] ?> class="l-call-to-action__title"><?= $block['title'] ?></<?= $block['tag'] ?>>
        <?php endif; ?>
        <?php if ($block['text'] !== '') : ?>
        <div class="l-call-to-action__text"><?= $block['text'] ?></div>
        <?php endif; ?>
        <?php if ($block['button'] !== '') : ?>
        <div class="l-call-to-action__action">
            <?php if ($box || $block['url'] === '') : ?>
            <span class="l-call-to-action__button"><?= $this->e($block['button']) ?></span>
            <?php else : ?>
            <a class="l-call-to-action__button"<?= $href ?>><?= $this->e($block['button']) ?></a>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </div>
    <?php if ($block['ribbon'] !== '') : ?>
    <div class="l-call-to-action__corner"><div class="l-call-to-action__ribbon"><?= $this->e($block['ribbon']) ?></div></div>
    <?php endif; ?>
</<?= $box ? 'a' : 'div' ?>>

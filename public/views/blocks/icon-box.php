<?php

declare(strict_types=1);

use Dotify\Lumos\Content\Icons;

/**
 * An icon with a title and a text, the icon above them or beside them. With a url, the title is the link;
 * the icon links there too, but only for the mouse, as the title already says where.
 *
 * @var \Dotify\Lumos\View $this
 * @var array{icon: string, title: string, text: string, url: string, tag: string, position: string} $block
 */
$icon = $block['icon'] === '' ? '' : Icons::html($block['icon'], $this);
$href = $this->e($block['url']);
?>
<div class="l-icon-box__box l-icon-box__box--<?= $block['position'] ?>">
    <?php if ($icon !== '' && $block['url'] === '') : ?>
    <span class="l-icon-box__icon"><?= $icon ?></span>
    <?php elseif ($icon !== '') : ?>
    <a class="l-icon-box__icon" href="<?= $href ?>" tabindex="-1" aria-hidden="true"><?= $icon ?></a>
    <?php endif; ?>
    <div class="l-icon-box__content">
        <?php if ($block['title'] !== '') : ?>
        <<?= $block['tag'] ?> class="l-icon-box__title"><?= $block['url'] === '' ? $block['title'] : '<a href="' . $href . '">' . $block['title'] . '</a>' ?></<?= $block['tag'] ?>>
        <?php endif; ?>
        <?php if ($block['text'] !== '') : ?>
        <p class="l-icon-box__text"><?= $block['text'] ?></p>
        <?php endif; ?>
    </div>
</div>

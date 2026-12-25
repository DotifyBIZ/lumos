<?php

declare(strict_types=1);

/**
 * @var \Dotify\Lumos\View $this
 * @var array{media: int|null, src?: string, width?: int|null, height?: int|null, alt: string, url: string} $block url checked when saved
 * @var bool $lazy below the first section: the browser loads it when it comes near
 */
if (!isset($block['src'])) {
    return;
}
$image = '<img class="l-image__img" src="' . $this->url($block['src']) . '"' . $this->srcset($block['media'])
    . ' alt="' . $this->e($block['alt']) . '"'
    . (isset($block['width'], $block['height']) ? ' width="' . $block['width'] . '" height="' . $block['height'] . '"' : '')
    . ($lazy ? ' loading="lazy"' : '') . ' decoding="async">';
?>
<?php if ($block['url'] === '') : ?>
<?= $image ?>
<?php else : ?>
<a href="<?= $this->e($block['url']) ?>"><?= $image ?></a>
<?php endif; ?>

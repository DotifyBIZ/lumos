<?php

declare(strict_types=1);

/**
 * The final number is in the page; counter.js counts up to it when it comes
 * into view, unless the visitor asked for less motion.
 *
 * @var \Dotify\Lumos\View $this
 * @var array{start: int|float, end: int|float, prefix: string, suffix: string, duration: int, separator: string, title: string} $block
 */
$decimals = strlen(substr(strrchr((string) $block['end'], '.') ?: '.', 1));
?>
<div class="l-counter__number"><span class="l-counter__prefix"><?= $this->e($block['prefix']) ?></span><span class="l-counter__value"
    data-l-count="<?= $this->e((string) $block['end']) ?>" data-l-from="<?= $this->e((string) $block['start']) ?>"
    data-l-duration="<?= $block['duration'] ?>" data-l-separator="<?= $this->e($block['separator']) ?>"><?=
    $this->e(number_format($block['end'], $decimals, '.', $block['separator'])) ?></span><span class="l-counter__suffix"><?=
    $this->e($block['suffix']) ?></span></div>
<?php if ($block['title'] !== '') : ?>
<div class="l-counter__title"><?= $this->e($block['title']) ?></div>
<?php endif; ?>

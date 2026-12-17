<?php

declare(strict_types=1);

use Dotify\Lumos\Content\Icons;

/**
 * Titles that open to show their text, one at a time or any number. A browser that cannot keep one open at a time
 * opens any number.
 *
 * @var \Dotify\Lumos\View $this
 * @var array{items: list<array{title: string, text: string}>, single: bool, open: bool, icon: string, active: string,
 *            position: string, tag: string} $block cleaned when saved
 * @var string $id the block's id, checked when saved
 */
$icons = $block['icon'] !== '' || $block['active'] !== '';
?>
<div class="l-accordion__list">
    <?php foreach ($block['items'] as $index => $item) : ?>
    <details class="l-accordion__item"<?= $block['single'] ? ' name="l-accordion-' . $id . '"' : '' ?><?= $index === 0 && $block['open'] ? ' open' : '' ?>>
        <summary class="l-accordion__title l-accordion__title--<?= $block['position'] ?>">
            <?php if ($icons) : ?>
            <span class="l-accordion__icon"><span class="l-accordion__closed"><?= $block['icon'] === '' ? '' : Icons::html($block['icon'], $this) ?></span><span
                class="l-accordion__opened"><?= $block['active'] === '' ? '' : Icons::html($block['active'], $this) ?></span></span>
            <?php endif; ?>
            <<?= $block['tag'] ?> class="l-accordion__label"><?= $this->e($item['title']) ?></<?= $block['tag'] ?>>
        </summary>
        <div class="l-accordion__text"><?= $item['text'] ?></div>
    </details>
    <?php endforeach; ?>
</div>

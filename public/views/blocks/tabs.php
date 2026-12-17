<?php

declare(strict_types=1);

/**
 * Titles in a row or a column, each showing its text when chosen; the first is chosen at first. tabs.js switches
 * them by click and by the arrow, Home and End keys, as the WAI-ARIA tabs pattern does.
 *
 * @var \Dotify\Lumos\View $this
 * @var array{items: list<array{title: string, text: string}>, layout: string} $block cleaned when saved
 * @var string $id the block's id, checked when saved
 */
?>
<div class="l-tabs__box l-tabs__box--<?= $block['layout'] ?>">
    <div class="l-tabs__bar" role="tablist"<?= $block['layout'] === 'vertical' ? ' aria-orientation="vertical"' : '' ?>>
        <?php foreach ($block['items'] as $index => $item) : ?>
        <button class="l-tabs__tab l-tabs__<?= $index === 0 ? 'current' : 'title' ?>" id="l-tab-<?= $id ?>-<?= $index ?>" type="button"
            role="tab" aria-selected="<?= $index === 0 ? 'true' : 'false' ?>" aria-controls="l-panel-<?= $id ?>-<?= $index ?>"<?= $index === 0 ? '' : ' tabindex="-1"' ?>><?= $this->e($item['title']) ?></button>
        <?php endforeach; ?>
    </div>
    <?php foreach ($block['items'] as $index => $item) : ?>
    <div class="l-tabs__panel" id="l-panel-<?= $id ?>-<?= $index ?>" role="tabpanel" aria-labelledby="l-tab-<?= $id ?>-<?= $index ?>"
        tabindex="0"<?= $index === 0 ? '' : ' hidden' ?>><?= $item['text'] ?></div>
    <?php endforeach; ?>
</div>

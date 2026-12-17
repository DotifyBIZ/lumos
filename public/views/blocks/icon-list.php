<?php

declare(strict_types=1);

use Dotify\Lumos\Content\Icons;

/**
 * A list of items, each an icon before its text, down the column or across it.
 *
 * @var \Dotify\Lumos\View $this
 * @var array{items: list<array{icon: string, text: string, url: string}>, layout: string} $block cleaned when saved
 */
?>
<ul class="l-icon-list__list l-icon-list__list--<?= $block['layout'] ?>">
    <?php foreach ($block['items'] as $item) :
        $tag = $item['url'] === '' ? 'span' : 'a';
        ?>
    <li><<?= $tag ?> class="l-icon-list__item"<?= $item['url'] === '' ? '' : ' href="' . $this->e($item['url']) . '"' ?>>
        <?php if ($item['icon'] !== '') : ?><span class="l-icon-list__icon"><?= Icons::html($item['icon'], $this) ?></span><?php endif; ?>
        <span class="l-icon-list__text"><?= $item['text'] ?></span></<?= $tag ?>></li>
    <?php endforeach; ?>
</ul>

<?php

declare(strict_types=1);

use Dotify\Lumos\Content\Entry;
use Dotify\Lumos\Content\Icons;

/**
 * Links to the post published before and after the one the view shares, in a post template, each with an arrow,
 * a label and the post's title.
 *
 * @var \Dotify\Lumos\View $this
 * @var array{previous: string, next: string, titles: bool, arrows: bool, category: bool} $block cleaned when saved
 */
$post = $this->get('post');
if (!$post instanceof Entry) {
    return;
}
/** @var \Dotify\Lumos\App $app */
$app = $this->get('app');
$home = rtrim((string) $this->get('home', '/'), '/');
$found = $app->entries()->neighbours($post, $block['category']);
?>
<nav class="l-post-navigation__nav">
    <?php foreach (['previous' => 'chevron-left', 'next' => 'chevron-right'] as $side => $arrow) : ?>
    <div class="l-post-navigation__side l-post-navigation__side--<?= $side ?>">
        <?php if ($found[$side] !== null) : ?>
        <a class="l-post-navigation__link" href="<?= $this->url($home . $found[$side]['path']) ?>" rel="<?= $side === 'previous' ? 'prev' : 'next' ?>">
            <?php if ($block['arrows']) : ?><span class="l-post-navigation__arrow"><?= Icons::html($arrow, $this) ?></span><?php endif; ?>
            <span class="l-post-navigation__words">
                <?php if ($block[$side] !== '') : ?><span class="l-post-navigation__label"><?= $this->e($block[$side]) ?></span><?php endif; ?>
                <?php if ($block['titles']) : ?><span class="l-post-navigation__title"><?= $this->e($found[$side]['title']) ?></span><?php endif; ?>
            </span>
        </a>
        <?php endif; ?>
    </div>
        <?php if ($side === 'previous') : ?><div class="l-post-navigation__separator"></div><?php endif; ?>
    <?php endforeach; ?>
</nav>

<?php

declare(strict_types=1);

use Dotify\Lumos\Content\Icons;

/**
 * An icon, linking where its url says.
 *
 * @var \Dotify\Lumos\View $this
 * @var array{icon: string, url: string} $block url checked when saved
 */
if ($block['icon'] === '') {
    return;
}
$icon = Icons::html($block['icon'], $this);
?>
<?php if ($block['url'] === '') : ?>
<span class="l-icon__icon"><?= $icon ?></span>
<?php else : ?>
<a class="l-icon__icon" href="<?= $this->e($block['url']) ?>"><?= $icon ?></a>
<?php endif; ?>

<?php

declare(strict_types=1);

use Dotify\Lumos\Content\Icons;

/**
 * A button, with an icon before or after its label when it has one.
 *
 * @var \Dotify\Lumos\View $this
 * @var array{label: string, url: string, icon?: string|null, position?: string|null} $block url checked when saved
 */
$icon = ($block['icon'] ?? '') === '' ? '' : Icons::html((string) $block['icon'], $this);
?>
<a class="l-button__link<?= $icon !== '' && ($block['position'] ?? '') === 'right' ? ' l-button__link--right' : '' ?>"<?php if ($block['url'] !== '') : ?> href="<?= $this->e($block['url']) ?>"<?php endif; ?>><?php if ($icon !== '') : ?><span class="l-button__icon"><?= $icon ?></span><?php endif; ?><?= $this->e($block['label']) ?></a>

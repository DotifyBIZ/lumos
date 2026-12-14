<?php

declare(strict_types=1);

/**
 * A place a link to #name scrolls to. It draws nothing the visitor sees.
 *
 * @var \Dotify\Lumos\View $this
 * @var array{anchor: string} $block letters, digits, _ and - only
 */
?>
<div class="l-anchor__target"<?= $block['anchor'] === '' ? '' : ' id="' . $block['anchor'] . '"' ?>></div>

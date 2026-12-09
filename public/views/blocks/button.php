<?php

declare(strict_types=1);

/**
 * @var \Dotify\Lumos\View $this
 * @var array{label: string, url: string} $block url checked when saved
 */
?>
<p class="button-row"><a class="button" href="<?= $this->e($block['url']) ?>"><?= $this->e($block['label']) ?></a></p>

<?php

declare(strict_types=1);

/**
 * @var \Dotify\Lumos\View $this
 * @var array{level: int, text: string} $block
 */
$level = min(4, max(2, (int) $block['level']));
?>
<h<?= $level ?>><?= $this->e($block['text']) ?></h<?= $level ?>>

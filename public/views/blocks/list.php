<?php

declare(strict_types=1);

/**
 * @var \Dotify\Lumos\View $this
 * @var array{ordered: bool, items: list<string>} $block items cleaned when saved
 */
$tag = $block['ordered'] ? 'ol' : 'ul';
?>
<<?= $tag ?>>
    <?php foreach ($block['items'] as $item) : ?>
    <li><?= $item ?></li>
    <?php endforeach; ?>
</<?= $tag ?>>

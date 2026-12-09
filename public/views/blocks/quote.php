<?php

declare(strict_types=1);

/**
 * @var \Dotify\Lumos\View $this
 * @var array{html: string, cite: string} $block html cleaned when saved
 */
?>
<figure class="quote">
    <blockquote><p><?= $block['html'] ?></p></blockquote>
    <?php if ($block['cite'] !== '') : ?>
    <figcaption><?= $this->e($block['cite']) ?></figcaption>
    <?php endif; ?>
</figure>

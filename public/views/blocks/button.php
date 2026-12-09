<?php

declare(strict_types=1);

/**
 * @var \Dotify\Lumos\View $this
 * @var array{label: string, url: string} $block url checked when saved
 */
?>
<a class="l-button__link"<?php if ($block['url'] !== '') : ?> href="<?= $this->e($block['url']) ?>"<?php endif; ?>><?= $this->e($block['label']) ?></a>

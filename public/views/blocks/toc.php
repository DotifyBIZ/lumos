<?php

declare(strict_types=1);

/**
 * The headings of the page, as links to them. The list is left to Toc::apply, once the whole page is drawn.
 *
 * @var \Dotify\Lumos\View $this
 * @var array{title: string, levels: list<int>, numbers: bool, scope: string} $block
 */
$title = $block['title'] !== '' ? $block['title'] : $this->translator()->t('Table of contents');
?>
<nav class="l-toc__nav" aria-label="<?= $this->e($title) ?>">
    <p class="l-toc__title"><?= $this->e($title) ?></p>
    <!--l-toc:<?= implode(',', $block['levels']) ?>|<?= $block['numbers'] ? 'ol' : 'ul' ?><?= $block['scope'] === 'content' ? '|content' : '' ?>-->
</nav>

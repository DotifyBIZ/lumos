<?php

declare(strict_types=1);

/**
 * A box that searches the site: it sends the visitor to the results at the language's home (SiteController), and
 * with live, its script shows the first few as they type.
 *
 * @var \Dotify\Lumos\View $this
 * @var string $id the block's id
 * @var array{placeholder: string, button: string, live: bool} $block
 */
$placeholder = $block['placeholder'] !== '' ? $block['placeholder'] : $this->translator()->t('Search the site');
?>
<form class="l-search__form" role="search" method="get" action="<?= $this->url((string) $this->get('home', '/')) ?>"<?= $block['live'] ? ' data-l-search' : '' ?>>
    <input class="l-search__input" type="search" name="s" placeholder="<?= $this->e($placeholder) ?>" aria-label="<?= $this->e($placeholder) ?>" autocomplete="off"<?= $block['live'] ? ' aria-controls="search-' . $this->e($id) . '" aria-autocomplete="list" aria-expanded="false"' : '' ?>>
    <button class="l-search__button" type="submit"><?= $this->e($block['button'] !== '' ? $block['button'] : $this->translator()->t('Search')) ?></button>
    <?php if ($block['live']) : ?>
    <ul class="l-search__results" id="search-<?= $this->e($id) ?>" hidden></ul>
    <?php endif; ?>
</form>

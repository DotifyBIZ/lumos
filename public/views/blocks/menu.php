<?php

declare(strict_types=1);

/**
 * A menu of the site (Menus), from the menus the page's controller shares.
 * Below the width its toggle names it folds behind a button, which
 * assets/blocks/menu.js opens; without the script it stays open.
 *
 * @var \Dotify\Lumos\View $this
 * @var array{menu: string, layout: string, toggle: string} $block
 */
$menus = $this->get('menus');
$menu = is_array($menus) ? ($menus[$block['menu']] ?? null) : null;
if (!is_array($menu) || ($menu['items'] ?? []) === []) {
    return;
}
$list = function (array $items, string $class) use (&$list): string {
    $html = '<ul class="' . $class . '">';
    foreach ($items as $item) {
        // An item that opens a submenu is marked, and menu.css draws its chevron.
        $parent = $item['children'] === [] ? '' : ' l-menu__item--parent';
        $html .= '<li class="l-menu__item' . $parent . '"><a class="l-menu__link" href="' . $this->e($item['href']) . '"'
            . ($item['current'] ? ' aria-current="page"' : '') . '>' . $this->e($item['label']) . '</a>'
            . ($item['children'] === [] ? '' : $list($item['children'], 'l-menu__dropdown')) . '</li>';
    }

    return $html . '</ul>';
};
?>
<nav class="l-menu__nav l-menu__nav--<?= $block['layout'] ?> l-menu__nav--fold-<?= $block['toggle'] ?>" aria-label="<?= $this->e((string) $menu['label']) ?>">
    <?php if ($block['toggle'] !== 'none') : ?>
    <button class="l-menu__toggle" type="button" aria-expanded="false" aria-label="<?= $this->t('Menu') ?>">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16"/></svg>
    </button>
    <?php endif; ?>
    <?= $list($menu['items'], 'l-menu__list') ?>
</nav>

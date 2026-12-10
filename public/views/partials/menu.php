<?php

declare(strict_types=1);

/**
 * A menu of the site, as View::menu() prints it: a list in a nav, each list
 * of items below its item. A theme may override this template.
 *
 * @var \Dotify\Lumos\View $this
 * @var string $location the place in the theme's theme.json
 * @var string $label the place's name, for people using screen readers
 * @var list<array{label: string, href: string, current: bool, children: list<mixed>}> $items
 */
$list = function (array $items) use (&$list): string {
    $html = '<ul class="menu__list">';
    foreach ($items as $item) {
        $html .= '<li class="menu__item"><a class="menu__link" href="' . $this->e($item['href']) . '"'
            . ($item['current'] ? ' aria-current="page"' : '') . '>' . $this->e($item['label']) . '</a>'
            . ($item['children'] === [] ? '' : $list($item['children'])) . '</li>';
    }

    return $html . '</ul>';
};
?>
<nav class="menu menu--<?= $this->e($location) ?>" aria-label="<?= $this->e($label) ?>"><?= $list($items) ?></nav>

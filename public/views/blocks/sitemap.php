<?php

declare(strict_types=1);

/**
 * Lists of the site's live pages or posts, or of its categories or tags, in the page's language, side by side. The page's controller
 * shares the language and its home address.
 *
 * @var \Dotify\Lumos\View $this
 * @var array{sections: list<array{source: string, title: string, order: string, empty: bool}>, columns: int, tag: string} $block
 */
/** @var \Dotify\Lumos\App $app */
$app = $this->get('app');
$locale = (string) $this->get('locale', '');
$home = rtrim((string) $this->get('home', '/'), '/');
// The categories and tags with a live post, asked for once for the whole block.
$used = null;
?>
<div class="l-sitemap__wrap l-sitemap--c<?= $block['columns'] ?>">
<?php foreach ($block['sections'] as $section) : ?>
    <?php
    $links = [];
    if (in_array($section['source'], ['page', 'post'], true)) {
        $order = ['oldest' => 'oldest', 'az' => 'title', 'za' => 'title'][$section['order']] ?? 'newest';
        // ponytail: 1000 entries a list, more than a sitemap page can usefully show.
        foreach ($app->entries()->latest($section['source'], $locale, 1000, null, 0, $order) as $entry) {
            $links[] = [$entry['title'], $home . $entry['path']];
        }
    } else {
        $used ??= array_flip(array_map(
            static fn (array $term): string => $term['taxonomy'] . '/' . $term['locale'] . '/' . $term['slug'],
            $app->terms()->used(),
        ));
        foreach ($app->terms()->all($section['source'], $locale) as $term) {
            if ($section['empty'] || isset($used[$term['taxonomy'] . '/' . $locale . '/' . $term['slug']])) {
                $links[] = [$term['name'], $home . '/' . $term['taxonomy'] . '/' . $term['slug']];
            }
        }
    }
    if ($section['order'] === 'za') {
        $links = array_reverse($links);
    }
    ?>
    <div class="l-sitemap__section">
        <?php if ($section['title'] !== '') : ?>
        <<?= $block['tag'] ?> class="l-sitemap__title"><?= $this->e($section['title']) ?></<?= $block['tag'] ?>>
        <?php endif; ?>
        <ul class="l-sitemap__list">
            <?php foreach ($links as [$name, $url]) : ?>
            <li class="l-sitemap__item"><a class="l-sitemap__link" href="<?= $this->url($url) ?>"><?= $this->e($name) ?></a></li>
            <?php endforeach; ?>
        </ul>
    </div>
<?php endforeach; ?>
</div>

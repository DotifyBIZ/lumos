<?php

declare(strict_types=1);

/**
 * What a visitor searched the site for, best first, a page at a time, at its home with ?s=. Drawn inside the
 * theme's layout; a theme replaces it by shipping its own search.php.
 *
 * @var \Dotify\Lumos\View $this
 * @var string $query
 * @var array{type: string, category: string, period: string} $chosen the filters chosen, each empty for all
 * @var array<string, string> $types type => its name, for the type filter
 * @var array<string, string> $categories slug => name, for the category filter
 * @var int $total how many entries were found, up to the most a search lists
 * @var list<array{title: string, path: string, published_at: string, excerpt: string,
 *                 image: array{src: string, width: int|null, height: int|null}|null}> $posts
 * @var int $page
 * @var bool $more
 */
$home = (string) $this->get('home', '/');
$said = $this->translator();
// The address of another page of these results.
$keep = array_filter(['s' => $query] + $chosen, static fn (string $value): bool => $value !== '');
$select = function (string $name, string $label, string $all, array $options) use ($chosen): string {
    $html = '<select class="search__filter" name="' . $name . '" aria-label="' . $this->e($label) . '"><option value="">' . $this->e($all) . '</option>';
    foreach ($options as $value => $text) {
        $html .= '<option value="' . $this->e((string) $value) . '"' . ((string) $value === $chosen[$name] ? ' selected' : '') . '>' . $this->e($text) . '</option>';
    }

    return $html . '</select>';
};
$this->layout('layout', ['title' => $query === '' ? $said->t('Search') : $said->t('Search: %s', $query)]);
?>
<section class="archive search">
    <h1 class="archive__title"><?= $this->t('Search') ?></h1>
    <form class="search__form" role="search" method="get" action="<?= $this->url($home) ?>">
        <input class="search__input" type="search" name="s" value="<?= $this->e($query) ?>" aria-label="<?= $this->t('Search the site') ?>">
        <button class="search__button" type="submit"><?= $this->t('Search') ?></button>
        <div class="search__filters">
            <?= $select('type', $said->t('Type'), $said->t('Everything'), $types) ?>
            <?php if ($categories !== []) : ?>
            <?= $select('category', $said->t('Category'), $said->t('All categories'), $categories) ?>
            <?php endif; ?>
            <?= $select('period', $said->t('Published'), $said->t('Any time'), ['month' => $said->t('Past month'), 'year' => $said->t('Past year')]) ?>
        </div>
    </form>
    <?php if ($query !== '') : ?>
    <p class="search__count" role="status"><?= $total === 0
        ? $this->t('Nothing was found for “%s”.', $query)
        : $this->plural('%d result for “%s”', '%d results for “%s”', $total, $query) ?></p>
    <?php endif; ?>
    <?= $this->insert('partials/post-cards', ['posts' => $posts, 'home' => $home, 'lazy' => false]) ?>
    <?php if ($page > 1 || $more) : ?>
    <nav class="archive__pages" aria-label="<?= $this->t('Pages of the list') ?>">
        <?php if ($page > 1) : ?>
        <a href="<?= $this->url($home, $keep + ($page > 2 ? ['page' => (string) ($page - 1)] : [])) ?>" rel="prev"><?= $this->t('Previous') ?></a>
        <?php endif; ?>
        <?php if ($more) : ?>
        <a href="<?= $this->url($home, $keep + ['page' => (string) ($page + 1)]) ?>" rel="next"><?= $this->t('Next') ?></a>
        <?php endif; ?>
    </nav>
    <?php endif; ?>
</section>

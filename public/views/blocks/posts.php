<?php

declare(strict_types=1);

/**
 * The newest posts in the page's language, of one category or all, or a content type's entries, as cards. The page's controller shares the
 * language and its home address.
 *
 * @var \Dotify\Lumos\View $this
 * @var array{count: int, category?: int|null, look?: string, image?: bool, date?: bool, excerpt?: bool, more?: string, tag?: string, type?: string,
 *   badge?: bool, author?: bool, format?: string, layout?: string, order?: string} $block
 * the fields after count missing when saved before they existed
 * @var bool $lazy
 */
$block += ['category' => null, 'look' => 'plain', 'image' => true, 'date' => true, 'excerpt' => true, 'more' => '', 'tag' => 'h3', 'type' => 'post',
    'badge' => false, 'author' => false, 'format' => 'short', 'layout' => 'grid', 'order' => 'newest'];
/** @var \Dotify\Lumos\App $app */
$app = $this->get('app');
$posts = $app->entries()->latest($block['type'], (string) $this->get('locale', ''), $block['count'], $block['type'] === 'post' ? $block['category'] : null, 0, $block['order']);
?>
<?php if ($posts === []) : ?>
<p class="l-posts__empty"><?= $this->t('No posts yet') ?></p>
<?php else : ?>
<?= $this->insert('partials/post-cards', ['posts' => $posts, 'home' => (string) $this->get('home', '/'), 'lazy' => $lazy, 'show' => $block]) ?>
<?php endif; ?>

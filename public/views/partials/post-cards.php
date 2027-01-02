<?php

declare(strict_types=1);

/**
 * Posts as cards: main image, title, date, summary and a read-more label, each of which a posts block may leave
 * out. The whole card links to the post. Used by the posts block and a theme's archive. On a card, as in Elementor's
 * cards, the author and date sit at its foot, under the read-more label, unless it is in a featured layout.
 *
 * @var \Dotify\Lumos\View $this
 * @var list<array{title: string, path: string, published_at: string, excerpt: string, author: string, category: string,
 *                 image: array{src: string, media?: int, width: int|null, height: int|null}|null}> $posts
 * @var string $home the language's home address, / or /en
 * @var bool $lazy
 * @var array{look: string, image: bool, date: bool, excerpt: bool, more: string, tag: string, badge?: bool, author?: bool,
 *            format?: string, layout?: string}|null $show
 */
$show ??= ['look' => 'plain', 'image' => true, 'date' => true, 'excerpt' => true, 'more' => '', 'tag' => 'h2'];
$show += ['badge' => false, 'author' => false, 'format' => 'short', 'layout' => 'grid'];
$featured = $show['layout'] === 'featured';
$card = $show['look'] === 'card';
// Not in a featured layout, whose side cards run in a row.
$foot = $card && !$featured;
$tag = in_array($show['tag'], \Dotify\Lumos\Content\Blocks::TAGS, true) ? $show['tag'] : 'h3';
?>
<div class="l-posts__grid<?= $card ? ' l-posts__grid--card' : '' ?><?= $featured ? ' l-posts__grid--featured' : '' ?>">
    <?php foreach ($posts as $index => $post) : ?>
    <?php if ($featured && $index === 1) : ?>
    <div class="l-posts__side">
    <?php endif; ?>
    <article class="l-posts__card">
        <?php if ($show['badge'] && $post['category'] !== '') : ?>
        <span class="l-posts__badge"><?= $this->e($post['category']) ?></span>
        <?php endif; ?>
        <?php if ($show['image'] && $post['image'] !== null) : ?>
        <img class="l-posts__image" src="<?= $this->url($post['image']['src']) ?>"<?= $this->srcset(
            $post['image']['media'] ?? null,
            $featured && $index === 0 ? '(min-width: 1140px) 1140px, 100vw' : '(min-width: 768px) 33vw, 100vw',
        ) ?> alt=""<?= $post['image']['width'] !== null
            ? ' width="' . $post['image']['width'] . '" height="' . $post['image']['height'] . '"' : '' ?><?= $this->loading($lazy) ?>>
        <?php endif; ?>
        <div class="l-posts__text">
            <<?= $tag ?> class="l-posts__title"><a href="<?= $this->url(rtrim($home, '/') . $post['path']) ?>"><?= $this->e($post['title']) ?></a></<?= $tag ?>>
            <?php
            $author = $show['author'] ? $post['author'] : '';
            $date = $show['date'] ? '<time datetime="' . $this->e(str_replace(' ', 'T', $post['published_at'])) . 'Z">'
                . $this->date($post['published_at'], ['long' => 'j F Y', 'iso' => 'Y-m-d'][$show['format']] ?? 'j.m.Y') . '</time>' : '';
            $by = $author !== '' ? $this->e($author) . ($date !== '' ? ' • ' : '') : '';
            $meta = $by . $date !== '' ? '<p class="l-posts__date">' . $by . $date . '</p>' : '';
            ?>
            <?= $foot ? '' : $meta ?>
            <?php if ($show['excerpt'] && $post['excerpt'] !== '') : ?>
            <p class="l-posts__excerpt"><?= $this->e($post['excerpt']) ?></p>
            <?php endif; ?>
            <?php if ($show['more'] !== '') : ?>
            <span class="l-posts__more" aria-hidden="true"><?= $this->e($show['more']) ?></span>
            <?php endif; ?>
        </div>
        <?= $foot ? $meta : '' ?>
    </article>
    <?php endforeach; ?>
    <?php if ($featured && count($posts) > 1) : ?>
    </div>
    <?php endif; ?>
</div>

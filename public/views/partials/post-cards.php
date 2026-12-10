<?php

declare(strict_types=1);

/**
 * Posts as cards: main image, title, date and summary. The whole card links
 * to the post. Used by the posts block and a theme's archive.
 *
 * @var \Dotify\Lumos\View $this
 * @var list<array{title: string, path: string, published_at: string, excerpt: string,
 *                 image: array{src: string, width: int|null, height: int|null}|null}> $posts
 * @var string $home the language's home address, / or /en
 * @var bool $lazy
 */
?>
<div class="l-posts__grid">
    <?php foreach ($posts as $post) : ?>
    <article class="l-posts__card">
        <?php if ($post['image'] !== null) : ?>
        <img class="l-posts__image" src="<?= $this->url($post['image']['src']) ?>" alt=""<?= $post['image']['width'] !== null
            ? ' width="' . $post['image']['width'] . '" height="' . $post['image']['height'] . '"' : '' ?><?= $lazy ? ' loading="lazy"' : '' ?>>
        <?php endif; ?>
        <h3 class="l-posts__title"><a href="<?= $this->url(rtrim($home, '/') . $post['path']) ?>"><?= $this->e($post['title']) ?></a></h3>
        <p class="l-posts__date"><time datetime="<?= $this->e(str_replace(' ', 'T', $post['published_at'])) ?>Z"><?=
            $this->date($post['published_at'], 'j.m.Y') ?></time></p>
        <?php if ($post['excerpt'] !== '') : ?>
        <p class="l-posts__excerpt"><?= $this->e($post['excerpt']) ?></p>
        <?php endif; ?>
    </article>
    <?php endforeach; ?>
</div>

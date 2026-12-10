<?php

declare(strict_types=1);

/**
 * A post: its title, date and main image above the text. A theme without
 * post.php shows posts with page.php.
 *
 * @var \Dotify\Lumos\View $this
 * @var \Dotify\Lumos\Content\Entry $entry
 * @var string $body the entry's text, drawn
 * @var array{src: string, width: int|null, height: int|null}|null $image
 * @var list<array{id: int, taxonomy: string, name: string, slug: string}> $terms categories, then tags
 */
$this->layout('layout', ['title' => $entry->title]);
?>
<article class="entry">
    <h1 class="entry__title"><?= $this->e($entry->title) ?></h1>
    <?php if ($entry->publishedAt !== null) : ?>
    <p class="entry__date"><time datetime="<?= $this->e(str_replace(' ', 'T', $entry->publishedAt)) ?>Z"><?= $this->date($entry->publishedAt, 'j.m.Y') ?></time></p>
    <?php endif; ?>
    <?php if ($terms !== []) : ?>
    <p class="entry__terms">
        <?php foreach ($terms as $term) : ?>
        <a href="<?= $this->url(rtrim((string) $this->get('home', '/'), '/') . '/' . $term['taxonomy'] . '/' . $term['slug']) ?>"><?=
            $term['taxonomy'] === 'tag' ? '#' : '' ?><?= $this->e($term['name']) ?></a>
        <?php endforeach; ?>
    </p>
    <?php endif; ?>
    <?php if ($image !== null) : ?>
    <img class="entry__image" src="<?= $this->url($image['src']) ?>" alt=""<?= $image['width'] !== null ? ' width="' . $image['width'] . '" height="' . $image['height'] . '"' : '' ?>>
    <?php endif; ?>
    <?= $body ?>
</article>

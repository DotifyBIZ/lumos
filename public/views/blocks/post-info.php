<?php

declare(strict_types=1);

use Dotify\Lumos\Content\Entry;
use Dotify\Lumos\Content\Icons;

/**
 * Facts of the post the view shares, in a post template: its author, date, time, categories or tags, or a text of
 * its own, each an icon before its text. An item with nothing to tell is left out.
 *
 * @var \Dotify\Lumos\View $this
 * @var array{items: list<array{type: string, icon: string, before: string, taxonomy: string, text: string}>,
 *            layout: string} $block cleaned when saved
 */
$post = $this->get('post');
if (!$post instanceof Entry) {
    return;
}
/** @var \Dotify\Lumos\App $app */
$app = $this->get('app');
$home = rtrim((string) $this->get('home', '/'), '/');
$terms = null;
?>
<ul class="l-post-info__list l-post-info__list--<?= $block['layout'] ?>">
    <?php foreach ($block['items'] as $item) :
        $text = match ($item['type']) {
            'author' => $this->e($post->authorName !== '' || $post->authorId === null
                ? $post->authorName : (string) $app->users()->find($post->authorId)?->name),
            'date' => $post->publishedAt === null ? '' : $this->date($post->publishedAt, 'j F Y'),
            'time' => $post->publishedAt === null ? '' : $this->date($post->publishedAt, 'H:i'),
            'terms' => implode(', ', array_map(
                fn (array $term): string => '<a href="' . $this->url($home . '/' . $term['taxonomy'] . '/' . $term['slug']) . '">'
                    . $this->e($term['name']) . '</a>',
                array_filter($terms ??= $app->terms()->of($post->id), fn (array $term): bool => $term['taxonomy'] === $item['taxonomy']),
            )),
            default => $this->e($item['text']),
        };
        if ($text === '') {
            continue;
        }
        ?>
    <li><span class="l-post-info__item">
        <?php if ($item['icon'] !== '') : ?><span class="l-post-info__icon"><?= Icons::html($item['icon'], $this) ?></span><?php endif; ?>
        <span class="l-post-info__text"><?= $item['before'] === '' ? '' : $this->e($item['before']) . ' ' ?><?= $text ?></span></span></li>
    <?php endforeach; ?>
</ul>

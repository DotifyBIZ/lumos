<?php

declare(strict_types=1);

/**
 * The categories and tags of the post the view shares, in a post template.
 *
 * @var \Dotify\Lumos\View $this
 */
$post = $this->get('post');
/** @var \Dotify\Lumos\App $app */
$app = $this->get('app');
$terms = $post instanceof \Dotify\Lumos\Content\Entry ? $app->terms()->of($post->id) : [];
$home = rtrim((string) $this->get('home', '/'), '/');
?>
<?php foreach ($terms as $term) : ?>
<a class="l-post-terms__link" href="<?= $this->url($home . '/' . $term['taxonomy'] . '/' . $term['slug']) ?>"><?=
    $term['taxonomy'] === 'tag' ? '#' : '' ?><?= $this->e($term['name']) ?></a>
<?php endforeach; ?>

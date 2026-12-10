<?php

declare(strict_types=1);

/**
 * The newest posts in the page's language, as cards. The page's controller
 * shares the language and its home address.
 *
 * @var \Dotify\Lumos\View $this
 * @var array{count: int} $block
 * @var bool $lazy
 */
/** @var \Dotify\Lumos\App $app */
$app = $this->get('app');
$home = (string) $this->get('home', '/');
$posts = $app->entries()->latest('post', (string) $this->get('locale', ''), $block['count']);
?>
<?php if ($posts === []) : ?>
<p class="l-posts__empty"><?= $this->t('No posts yet') ?></p>
<?php else : ?>
<div class="l-posts__grid">
    <?php foreach ($posts as $post) : ?>
    <article class="l-posts__card">
        <?php if ($post['image'] !== null) : ?>
        <img class="l-posts__image" src="<?= $this->e($this->url($post['image']['src'])) ?>" alt=""<?= $post['image']['width'] !== null
            ? ' width="' . $post['image']['width'] . '" height="' . $post['image']['height'] . '"' : '' ?><?= $lazy ? ' loading="lazy"' : '' ?>>
        <?php endif; ?>
        <h3 class="l-posts__title"><a href="<?= $this->e($this->url(rtrim($home, '/') . $post['path'])) ?>"><?= $this->e($post['title']) ?></a></h3>
        <p class="l-posts__date"><time datetime="<?= $this->e(str_replace(' ', 'T', $post['published_at'])) ?>Z"><?=
            $this->date($post['published_at'], 'j.m.Y') ?></time></p>
        <?php if ($post['excerpt'] !== '') : ?>
        <p class="l-posts__excerpt"><?= $this->e($post['excerpt']) ?></p>
        <?php endif; ?>
    </article>
    <?php endforeach; ?>
</div>
<?php endif; ?>

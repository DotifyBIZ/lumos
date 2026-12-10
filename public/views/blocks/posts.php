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
$posts = $app->entries()->latest('post', (string) $this->get('locale', ''), $block['count']);
?>
<?php if ($posts === []) : ?>
<p class="l-posts__empty"><?= $this->t('No posts yet') ?></p>
<?php else : ?>
<?= $this->insert('partials/post-cards', ['posts' => $posts, 'home' => (string) $this->get('home', '/'), 'lazy' => $lazy]) ?>
<?php endif; ?>

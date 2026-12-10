<?php

declare(strict_types=1);

/**
 * The newest posts as an RSS 2.0 feed, at /feed in each language.
 *
 * @var \Dotify\Lumos\View $this
 * @var string $title the site's name
 * @var string $base the site's address in this language, without a slash at the end
 * @var string $locale
 * @var list<array{title: string, path: string, published_at: string, excerpt: string}> $posts
 */
echo '<?xml version="1.0" encoding="UTF-8"?>', "\n";
?>
<rss version="2.0">
<channel>
<title><?= $this->e($title) ?></title>
<link><?= $this->e($base) ?>/</link>
<description><?= $this->e($title) ?></description>
<language><?= $this->e($locale) ?></language>
<?php foreach ($posts as $post) : ?>
<item>
<title><?= $this->e($post['title']) ?></title>
<link><?= $this->e($base . $post['path']) ?></link>
<guid isPermaLink="true"><?= $this->e($base . $post['path']) ?></guid>
<pubDate><?= gmdate(DATE_RSS, (int) strtotime($post['published_at'] . ' UTC')) ?></pubDate>
<?php if ($post['excerpt'] !== '') : ?>
<description><?= $this->e($post['excerpt']) ?></description>
<?php endif; ?>
</item>
<?php endforeach; ?>
</channel>
</rss>

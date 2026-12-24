<?php

declare(strict_types=1);

/**
 * The author of the post the view shares, in a post template: their initials and name. Lumos keeps no picture or
 * biography of a person, so those are not drawn.
 *
 * @var \Dotify\Lumos\View $this
 */
$post = $this->get('post');
/** @var \Dotify\Lumos\App $app */
$app = $this->get('app');
if (!$post instanceof \Dotify\Lumos\Content\Entry) {
    return;
}
$name = $post->authorName !== '' || $post->authorId === null ? $post->authorName : (string) $app->users()->find($post->authorId)?->name;
if ($name === '') {
    return;
}
$initials = '';
foreach (array_slice(preg_split('/\s+/u', trim($name)) ?: [], 0, 2) as $word) {
    $initials .= mb_strtoupper(mb_substr($word, 0, 1));
}
?>
<span class="l-post-author__avatar" aria-hidden="true"><?= $this->e($initials) ?></span>
<span class="l-post-author__name"><?= $this->e($name) ?></span>

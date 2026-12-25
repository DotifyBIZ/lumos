<?php

declare(strict_types=1);

/**
 * The author of the post the view shares, in a post template: their picture or else their initials, their name and their bio.
 * An author who is a name only, as an imported post's, has no picture or bio.
 *
 * @var \Dotify\Lumos\View $this
 */
$post = $this->get('post');
/** @var \Dotify\Lumos\App $app */
$app = $this->get('app');
if (!$post instanceof \Dotify\Lumos\Content\Entry) {
    return;
}
$person = $post->authorName !== '' || $post->authorId === null ? null : $app->users()->find($post->authorId);
$name = $person === null ? $post->authorName : $person->name;
if ($name === '') {
    return;
}
$initials = '';
foreach (array_slice(preg_split('/\s+/u', trim($name)) ?: [], 0, 2) as $word) {
    $initials .= mb_strtoupper(mb_substr($word, 0, 1));
}
$picture = $person?->pictureId === null ? null : $app->media()->image($person->pictureId);
?>
<?php if ($picture !== null) : ?>
<img class="l-post-author__avatar l-post-author__picture" src="<?= $this->url($picture['src']) ?>"<?= $this->srcset($person->pictureId, '48px') ?> alt=""
    <?= isset($picture['width'], $picture['height']) ? 'width="' . $picture['width'] . '" height="' . $picture['height'] . '"' : '' ?> loading="lazy">
<?php else : ?>
<span class="l-post-author__avatar" aria-hidden="true"><?= $this->e($initials) ?></span>
<?php endif; ?>
<span class="l-post-author__name"><?= $this->e($name) ?></span>
<?php if ($person !== null && $person->bio !== '') : ?>
<p class="l-post-author__bio"><?= nl2br($this->e($person->bio)) ?></p>
<?php endif; ?>

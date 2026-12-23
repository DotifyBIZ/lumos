<?php

declare(strict_types=1);

/**
 * A post's approved comments and the form for a new one, below its text (SiteController). A field people never
 * see stays empty in their comments; the token says when the form was drawn.
 *
 * @var \Dotify\Lumos\View $this
 * @var \Dotify\Lumos\Content\Entry $entry
 * @var list<array{id: int, name: string, body: string, created_at: string}> $comments
 * @var \Dotify\Lumos\Auth\User|null $user someone signed in: their account's name is used
 * @var array{name: string}|null $member a visitor signed in to their account: its name and address are used
 * @var bool $open this visitor may write one
 * @var string $token
 * @var string $result sent, invalid, expired or busy after a comment was sent; empty otherwise
 */
$notices = [
    'sent' => $this->t('Thank you. Your comment will appear once it is approved.'),
    'invalid' => $this->t('Your comment was not sent: fill in every field, with at most 5000 characters of comment.'),
    'expired' => $this->t('Your comment was not sent. Please try again.'),
    'busy' => $this->t('Your comment was not sent: too many were sent from here. Try again in a few minutes.'),
];
?>
<section class="l-comments" id="comments" aria-labelledby="comments-title">
    <h2 class="l-comments__title" id="comments-title"><?= $this->t('Comments') ?></h2>
    <?php if ($comments !== []) : ?>
    <ol class="l-comments__list">
        <?php foreach ($comments as $comment) : ?>
        <li class="l-comment" id="comment-<?= $comment['id'] ?>">
            <p class="l-comment__meta"><strong><?= $this->e($comment['name']) ?></strong>
                <time datetime="<?= $this->e(str_replace(' ', 'T', $comment['created_at'])) ?>Z"><?= $this->date($comment['created_at'], 'j.m.Y') ?></time></p>
            <div class="l-comment__body"><?= nl2br($this->e($comment['body']), false) ?></div>
        </li>
        <?php endforeach; ?>
    </ol>
    <?php endif; ?>
    <?php if (isset($notices[$result])) : ?>
    <p class="l-comments__notice" role="status"><?= $this->e($notices[$result]) ?></p>
    <?php endif; ?>
    <?php if ($open) : ?>
    <form class="l-comments__form" method="post" action="<?= $this->url('/comments') ?>">
        <input type="hidden" name="entry" value="<?= $entry->id ?>">
        <input type="hidden" name="token" value="<?= $this->e($token) ?>">
        <div class="l-comments__trap" aria-hidden="true">
            <label>Website <input name="website" tabindex="-1" autocomplete="off"></label>
        </div>
        <?php if ($user === null && ($member ?? null) === null) : ?>
        <p class="l-comments__field">
            <label for="comment-name"><?= $this->t('Name') ?></label>
            <input id="comment-name" name="name" required maxlength="100" autocomplete="name">
        </p>
        <p class="l-comments__field">
            <label for="comment-email"><?= $this->t('Email') ?></label>
            <input id="comment-email" name="email" type="email" required maxlength="190" autocomplete="email">
        </p>
        <?php endif; ?>
        <p class="l-comments__field l-comments__field--wide">
            <label for="comment-body"><?= $this->t('Comment') ?></label>
            <textarea id="comment-body" name="body" required maxlength="5000" rows="5"></textarea>
        </p>
        <p><button class="l-comments__send" type="submit"><?= $this->t('Send') ?></button></p>
    </form>
    <?php else : ?>
    <p class="l-comments__notice"><a href="<?= $this->url('/account/sign-in', ['back' => $this->get('app')->request()->path]) ?>"><?= $this->t('Sign in to comment.') ?></a></p>
    <?php endif; ?>
</section>

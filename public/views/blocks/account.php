<?php

declare(strict_types=1);

/**
 * A visitor's way in to their account (AccountController): the account's name once signed in, otherwise links to
 * sign in and, where visitors may register, to create an account. A page is kept for visitors without a session
 * only, so those always see the links.
 *
 * @var \Dotify\Lumos\View $this
 */
/** @var \Dotify\Lumos\App $app */
$app = $this->get('app');
$member = $app->member();
?>
<ul class="l-account__list">
    <?php if ($member !== null) : ?>
    <li><a class="l-account__link" href="<?= $this->url('/account') ?>"><?= $this->e($member['name']) ?></a></li>
    <?php else : ?>
    <li><a class="l-account__link" href="<?= $this->url('/account/sign-in', ['back' => $app->request()->path]) ?>"><?= $this->t('Sign in') ?></a></li>
        <?php if ($app->settings()->bool('members.registration')) : ?>
    <li><a class="l-account__link" href="<?= $this->url('/account/register') ?>"><?= $this->t('Create an account') ?></a></li>
        <?php endif; ?>
    <?php endif; ?>
</ul>

<?php

declare(strict_types=1);

/**
 * The site's logo, set in its settings, linking to the home page of the
 * page's language; the site's name while it has no logo.
 *
 * @var \Dotify\Lumos\View $this
 */
/** @var \Dotify\Lumos\App $app */
$app = $this->get('app');
$name = $app->settings()->string('site.name', 'Lumos');
$id = $app->settings()->int('site.logo');
$image = $id > 0 ? $app->media()->image($id) : null;
?>
<a class="l-site-logo__link" href="<?= $this->url((string) $this->get('home', '/')) ?>" rel="home">
    <?php if ($image === null) : ?>
    <span class="l-site-logo__name"><?= $this->e($name) ?></span>
    <?php else : ?>
    <img class="l-site-logo__img" src="<?= $this->url($image['src']) ?>" alt="<?= $this->e($name) ?>"<?= isset($image['width'], $image['height'])
        ? ' width="' . $image['width'] . '" height="' . $image['height'] . '"' : '' ?> decoding="async">
    <?php endif; ?>
</a>

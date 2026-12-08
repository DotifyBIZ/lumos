<?php

declare(strict_types=1);

/**
 * The frame of every sign-in page: the site leads, Lumos signs off small.
 *
 * @var \Dotify\Lumos\View $this
 * @var string $content
 * @var string $title already translated
 */
/** @var \Dotify\Lumos\App $app */
$app = $this->get('app');
$siteName = $app->isInstalled() ? $app->settings()->string('site.name', 'Lumos') : 'Lumos';
?>
<!doctype html>
<html lang="<?= $this->e($this->translator()->locale()) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="csrf-token" content="<?= $this->e($app->csrf()->token()) ?>">
    <title><?= $this->e($title) ?> · <?= $this->e($siteName) ?></title>
    <link rel="stylesheet" href="<?= $this->asset('assets/lumos.css') ?>">
    <script src="<?= $this->asset('assets/webauthn.js') ?>" defer></script>
    <script src="<?= $this->asset('assets/lumos.js') ?>" defer></script>
</head>
<body class="auth">
<div class="auth">
    <div class="auth__glow" aria-hidden="true"></div>
    <main class="auth__panel">
        <div class="auth__brand"><span><?= $this->e($siteName) ?></span></div>
        <?= $this->insert('partials/flashes') ?>
        <?= $content ?>
        <p class="auth__footer"><?= $this->icon('sparkles', 'icon icon--sm') ?> <?= $this->t('Powered by Lumos') ?></p>
    </main>
</div>
</body>
</html>

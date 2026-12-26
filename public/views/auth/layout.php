<?php

declare(strict_types=1);

/**
 * The frame of every sign-in page: the site leads, Lumos signs off small.
 *
 * @var \Dotify\Lumos\View $this
 * @var string $content
 * @var string $title already translated
 * @var string|null $install the installer's step: the light grows with each one
 */
/** @var \Dotify\Lumos\App $app */
$app = $this->get('app');
$siteName = $app->isInstalled() ? $app->settings()->string('site.name', 'Lumos') : 'Lumos';
$install ??= null;
$light = ['database' => 2, 'site' => 3][$install] ?? 1;
$greeting = [
    1 => [$this->t('Hello.'), $this->t('Time to let some light in.')],
    2 => [$this->t('Good.'), $this->t('The light is coming in.')],
    3 => [$this->t('Nearly there.'), $this->t('One last step, then full light.')],
][$light];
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
<div class="auth auth--split<?= $install !== null ? ' auth--light-' . $light : '' ?>">
    <header class="auth__hero">
        <div class="auth__glow" aria-hidden="true"></div>
        <div class="auth__greeting">
            <p class="auth__site"><?= $this->e($siteName) ?></p>
            <p class="auth__hello"><?= $greeting[0] ?><br><?= $greeting[1] ?></p>
        </div>
    </header>
    <main class="auth__main">
        <div class="auth__panel">
            <?= $this->insert('partials/flashes') ?>
            <?= $content ?>
            <?php if ($install === null) : ?>
            <p class="auth__footer"><?= $this->icon('sparkles', 'icon icon--sm') ?> <?= $this->t('Powered by Lumos') ?></p>
            <?php endif; ?>
        </div>
    </main>
</div>
</body>
</html>

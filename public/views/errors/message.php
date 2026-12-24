<?php

declare(strict_types=1);

/**
 * A standalone page for errors and notices: it needs nothing but this file and
 * the stylesheet, so it renders even when the rest of the site cannot. A 503, while the database is updated
 * (App::migrate), reloads itself.
 *
 * @var \Dotify\Lumos\View $this
 * @var int    $status
 * @var string $title   already translated
 * @var string $message already translated
 */
?>
<!doctype html>
<html lang="<?= $this->e($this->translator()->locale()) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <?php if ($status === 503) : ?><meta http-equiv="refresh" content="10"><?php endif; ?>
    <title><?= $this->e($title) ?></title>
    <link rel="stylesheet" href="<?= $this->asset('assets/lumos.css') ?>">
</head>
<body class="auth">
<div class="auth">
    <div class="auth__glow" aria-hidden="true"></div>
    <main class="auth__panel">
        <section class="auth__card">
            <div class="stack stack--sm">
                <?php if ($status !== 503) : ?>
                <p><span class="badge badge--neutral"><?= $this->e($status) ?></span></p>
                <?php endif; ?>
                <h1 class="auth__title"><?= $this->e($title) ?></h1>
                <p class="auth__text"><?= $this->e($message) ?></p>
            </div>
        </section>
        <p class="auth__footer"><?= $this->t('Powered by Lumos') ?></p>
    </main>
</div>
</body>
</html>

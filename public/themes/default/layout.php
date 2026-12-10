<?php

declare(strict_types=1);

/**
 * The frame of every page of the default theme. A theme is a folder in
 * themes/ with this file, page.php, welcome.php and 404.php; it may also
 * override any core template, such as blocks/heading.php. Its theme.json
 * names the places it shows a menu in, printed with $this->menu(). Only its assets/
 * folder is served to browsers. A theme prints "head" after its own
 * stylesheet: the page's own styles and scripts, which must come last.
 *
 * @var \Dotify\Lumos\View $this
 * @var string $content
 * @var string $title
 */
$siteName = (string) $this->get('siteName');
?>
<!doctype html>
<html lang="<?= $this->e((string) $this->get('locale')) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= $this->e($title === $siteName ? $title : $title . ' · ' . $siteName) ?></title>
    <link rel="stylesheet" href="<?= $this->asset('themes/' . $this->get('theme') . '/assets/theme.css') ?>">
    <?= (string) $this->get('head', '') ?>
</head>
<body>
    <header class="site-header">
        <a class="site-header__name" href="<?= $this->url((string) $this->get('home')) ?>"><?= $this->e($siteName) ?></a>
        <?= $this->menu('primary') ?>
    </header>
    <main class="site-main" id="content">
        <?= $content ?>
    </main>
    <footer class="site-footer">
        <?= $this->menu('footer') ?>
        <p><?= $this->t('Powered by Lumos') ?></p>
    </footer>
</body>
</html>

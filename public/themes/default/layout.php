<?php

declare(strict_types=1);

/**
 * The frame of every page of the default theme. A theme is a folder in
 * themes/ with this file, page.php, welcome.php and 404.php; it may also
 * override any core template, such as blocks/heading.php. Its theme.json
 * names the places it shows a menu in, printed with $this->menu(). Only its assets/
 * folder is served to browsers. A theme prints "head" after its own
 * stylesheet: the page's own styles and scripts, which must come last.
 * "frame" is how the entry asks to be framed: theme (in the theme's column),
 * full (across the whole width) or canvas (full width, without the header
 * and footer). A header or footer built in the editor (ThemeParts) comes in
 * "parts", drawn; a theme prints it in place of its own.
 *
 * @var \Dotify\Lumos\View $this
 * @var string $content
 * @var string $title
 */
$siteName = (string) $this->get('siteName');
$frame = (string) $this->get('frame', 'theme');
$parts = (array) $this->get('parts', []);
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
    <?php if ($frame === 'canvas') : ?>
    <?php elseif (isset($parts['header'])) : ?>
    <?= $parts['header'] ?>
    <?php else : ?>
    <header class="site-header">
        <a class="site-header__name" href="<?= $this->url((string) $this->get('home')) ?>"><?= $this->e($siteName) ?></a>
        <?= $this->menu('primary') ?>
    </header>
    <?php endif; ?>
    <main class="site-main<?= $frame === 'theme' ? '' : ' site-main--full' ?>" id="content">
        <?= $content ?>
    </main>
    <?php if ($frame === 'canvas') : ?>
    <?php elseif (isset($parts['footer'])) : ?>
    <?= $parts['footer'] ?>
    <?php else : ?>
    <footer class="site-footer">
        <?= $this->menu('footer') ?>
        <p><?= $this->t('Powered by Lumos') ?></p>
    </footer>
    <?php endif; ?>
    <?= $parts['popups'] ?? '' ?>
</body>
</html>

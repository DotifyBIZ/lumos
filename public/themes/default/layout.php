<?php

declare(strict_types=1);

use Dotify\Lumos\Content\Contact;

/**
 * The frame of every page of the default theme. A theme is a folder in
 * themes/ with this file, page.php, welcome.php and 404.php; it may also
 * override any core template, such as blocks/heading.php. Its theme.json
 * names the places it shows a menu in, printed with $this->menu(), and under
 * "sources" any other origins its pages load from, by directive
 * ({"style-src": ["https://cdn.example.com"]}). Only its assets/
 * folder is served to browsers. A theme prints "head" after its own
 * stylesheet: the page's own styles and scripts, which must come last.
 * "frame" is how the entry asks to be framed: theme (in the theme's column),
 * full (across the whole width) or canvas (full width, without the header
 * and footer). A header or footer built in the editor (ThemeParts) comes in
 * "parts", drawn; a theme prints it in place of its own. Its own footer shows
 * the company and contact details of the site's settings (Contact).
 * "documentTitle", when an entry sets its own search title, is the whole
 * title, without the site's name.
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
    <title><?= $this->e($this->get('documentTitle') ?? ($title === $siteName ? $title : $title . ' · ' . $siteName)) ?></title>
    <link rel="stylesheet" href="<?= $this->asset('themes/' . $this->get('theme') . '/assets/theme.css') ?>">
    <script src="<?= $this->asset('themes/' . $this->get('theme') . '/assets/menu.js') ?>" defer></script>
    <?= (string) $this->get('head', '') ?>
</head>
<body>
    <a class="skip-link" href="#content"><?= $this->t('Skip to content') ?></a>
    <?php if ($frame === 'canvas') : ?>
    <?php elseif (isset($parts['header'])) : ?>
    <?= $parts['header'] ?>
    <?php else : ?>
    <?php
    /** @var \Dotify\Lumos\App $app */
    $app = $this->get('app');
    $logo = $app->settings()->int('site.logo');
    $logo = $logo > 0 ? $app->media()->image($logo) : null;
    // The name shows without a logo, or beside one when the settings say so; the tagline goes with it.
    $named = $logo === null || $app->settings()->bool('site.header_name');
    $tagline = $named ? $app->settings()->string('site.tagline') : '';
    ?>
    <header class="site-header">
        <a class="site-header__name" href="<?= $this->url((string) $this->get('home')) ?>" rel="home">
            <?php if ($logo !== null) : ?>
            <img class="site-header__logo" src="<?= $this->url($logo['src']) ?>"<?= $this->srcset($app->settings()->int('site.logo'), '12rem') ?> alt="<?= $named ? '' : $this->e($siteName) ?>"<?= isset($logo['width'], $logo['height'])
                ? ' width="' . $logo['width'] . '" height="' . $logo['height'] . '"' : '' ?>>
            <?php endif; ?>
            <?php if ($logo === null && $tagline === '') : ?>
            <?= $this->e($siteName) ?>
            <?php elseif ($named) : ?>
            <span class="site-header__text"><span class="site-header__title"><?= $this->e($siteName) ?></span><?php if ($tagline !== '') :
                ?><span class="site-header__tagline"><?= $this->e($tagline) ?></span><?php endif; ?></span>
            <?php endif; ?>
        </a>
        <?php $menu = $this->menu('primary'); ?>
        <?php if ($app->settings()->bool('site.header_search')) : ?>
        <a class="site-header__search" href="<?= $this->url((string) $this->get('home')) ?>?s=" aria-label="<?= $this->t('Search the site') ?>"><?=
            \Dotify\Lumos\Content\Icons::svg('magnifying-glass') ?></a>
        <?php endif; ?>
        <?php if ($menu !== '') : ?>
        <button class="site-header__toggle" type="button" aria-expanded="false" aria-controls="site-menu" hidden><?=
            \Dotify\Lumos\Content\Icons::svg('bars-3') . \Dotify\Lumos\Content\Icons::svg('x-mark') ?><span class="site-header__label"><?= $this->t('Show menu') ?></span></button>
        <div class="site-header__menu" id="site-menu"><?= $menu ?></div>
        <?php endif; ?>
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
        <?php
        /** @var \Dotify\Lumos\App $app */
        $app = $this->get('app');
        $contact = Contact::all($app->settings());
        $lines = array_filter([
            $this->e($contact['company']),
            nl2br($this->e($contact['address']), false),
            implode(' · ', array_filter([
                $contact['phone'] === '' ? '' : '<a href="' . $this->e(Contact::tel($contact['phone'])) . '">' . $this->e($contact['phone']) . '</a>',
                $contact['email'] === '' ? '' : '<a href="mailto:' . $this->e($contact['email']) . '">' . $this->e($contact['email']) . '</a>',
            ])),
            $contact['tax_id'] === '' ? '' : $this->t('Tax ID') . ': ' . $this->e($contact['tax_id']),
        ]);
        $profiles = Contact::profiles($app->settings());
        $names = ['facebook' => 'Facebook', 'instagram' => 'Instagram', 'x' => 'X', 'linkedin' => 'LinkedIn', 'youtube' => 'YouTube', 'tiktok' => 'TikTok'];
        ?>
        <?php if ($lines !== []) : ?>
        <address class="site-footer__contact"><?= implode('<br>', $lines) ?></address>
        <?php endif; ?>
        <?php if ($profiles !== []) : ?>
        <ul class="site-footer__profiles">
            <?php foreach ($profiles as $profile) : ?>
            <li><a href="<?= $this->e($profile['url']) ?>" target="_blank" rel="noopener"><?= $names[$profile['network']] ?></a></li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>
        <p><?= $this->t('Powered by Lumos') ?></p>
    </footer>
    <?php endif; ?>
    <?= $parts['popups'] ?? '' ?>
</body>
</html>

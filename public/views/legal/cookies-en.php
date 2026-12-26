<?php

declare(strict_types=1);

/**
 * The cookie policy in English, drafted by PrivacyController::policy() from the cookies this site sets and the tools
 * its cookie banner loads, by the banner's categories: necessary, statistics and marketing. Each <h2> starts a text
 * block of the page. Its facts are those of cookies-pl.
 *
 * @var \Dotify\Lumos\View $this
 * @var string $site
 * @var string $url
 * @var string $company
 * @var string $address
 * @var string $email
 * @var bool $accounts
 * @var bool $stats the site's own statistics
 * @var bool $consent the cookie banner is shown
 * @var array{ga4: string, gtm: string, matomo_url: string, matomo_site: string, pixel: string} $tools
 * @var array{statistics: list<string>, marketing: list<string>} $own the names of the site's own code, by category
 * @var bool $background YouTube background videos
 * @var bool $videos
 * @var bool $maps
 * @var string $cookie the session cookie's name
 * @var string|null $today
 */
$or = fn (string $value, string $blank): string => $value !== '' ? $this->e($value) : $blank;
$google = $tools['ga4'] !== '' || $tools['gtm'] !== '';
$matomo = (string) parse_url($tools['matomo_url'], PHP_URL_HOST);
$statistics = $google || $matomo !== '' || $own['statistics'] !== [];
$item = fn (string $name): string => '<li><strong>' . $this->e($name) . '</strong>: [its cookies and how long they last].</li>';
?>
<p>This policy explains which cookies and similar technologies, such as browser storage, the website <?= $this->e($site) ?> (<?= $this->e($url) ?>) uses. Cookies are small files a website keeps in your browser. As Article 399 of the Polish Electronic Communications Law of 12 July 2024 requires, we ask for your consent to all but the necessary ones.</p>

<h2>Who is responsible</h2>
<p><?= $or($company, '[controller\'s name]') ?>, <?= $address !== '' ? nl2br($this->e($address), false) : '[address]' ?>, <?= $or($email, '[email address]') ?>.</p>

<h2>Necessary</h2>
<p>The site does not work without them, so they need no consent.</p>
<ul>
    <li><strong><?= $this->e($cookie) ?></strong>: keeps you signed in<?= $accounts ? ' to your account or' : '' ?> to the site's admin. Set only on sign-in pages and once you sign in; removed when you sign out or close the browser.</li>
    <li><strong>lumos_theme</strong>: remembers the light or dark look of the site's admin for people who change it; for a year.</li>
    <?php if ($consent) : ?><li><strong>lumos-consent</strong> (browser storage): remembers your choice in the cookie banner until you change it or clear your browser's data.</li><?php endif; ?>
</ul>
<?php if ($stats) : ?>
<p>The site's own statistics use no cookies and no browser storage.</p>
<?php endif; ?>

<?php if ($statistics) : ?>
<h2>Statistics</h2>
<p>They help us see how the site is used. We load them only with your consent.</p>
<ul>
    <?php if ($tools['ga4'] !== '') : ?><li><strong>Google Analytics</strong> (Google Ireland Ltd.): _ga, _ga_*; up to 2 years.</li><?php endif; ?>
    <?php if ($tools['gtm'] !== '') : ?><li><strong>Google Tag Manager</strong> (Google Ireland Ltd.): loads the tools we set up in it: [list them].</li><?php endif; ?>
    <?php if ($matomo !== '') : ?><li><strong>Matomo</strong> (<?= $this->e($matomo) ?>): _pk_id, for 13 months; _pk_ses, for 30 minutes.</li><?php endif; ?>
    <?= implode('', array_map($item, $own['statistics'])) ?>
</ul>
<?php endif; ?>

<?php if ($tools['gtm'] !== '' || $tools['pixel'] !== '' || $own['marketing'] !== []) : ?>
<h2>Marketing</h2>
<p>They measure how well our ads work and show you ads that suit you. We load them only with your consent.</p>
<ul>
    <?php if ($tools['pixel'] !== '') : ?><li><strong>Meta Pixel</strong> (Meta Platforms Ireland Ltd.): _fbp; for 3 months.</li><?php endif; ?>
    <?php if ($tools['gtm'] !== '') : ?><li>[Marketing tools set up in Google Tag Manager, with their cookies.]</li><?php endif; ?>
    <?= implode('', array_map($item, $own['marketing'])) ?>
</ul>
<?php else : ?>
<h2><?= $statistics ? 'Marketing' : 'Statistics and marketing' ?></h2>
<p>The site uses no marketing<?= !$statistics ? ' or statistics' : '' ?> cookies.</p>
<?php endif; ?>

<?php if ($background || $videos || $maps) : ?>
<h2>Content from other services</h2>
<p><?= implode(' ', array_filter([
    $background ? 'YouTube videos in the background of some sections load with the page.' : '',
    $videos ? 'YouTube videos load only when you click them.' : '',
    $maps ? 'Google maps load only when you click them.' : '',
])) ?> These services may then set their own cookies, under Google's rules.</p>
<?php endif; ?>

<h2>Changing your choice</h2>
<?php if ($consent) : ?>
<p>You may change or withdraw your consent at any time in the <a href="#cookie-settings">cookie settings</a>. When you withdraw it, we remove those tools' cookies from your browser.</p>
<?php endif; ?>
<p>You can also block or delete cookies in your browser's settings. If you block the necessary ones, signing in may not work.</p>
<p>Last updated: <?= $this->date($today, 'Y-m-d') ?>.</p>

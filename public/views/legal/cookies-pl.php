<?php

declare(strict_types=1);

/**
 * The cookie policy in Polish, drafted by PrivacyController::policy() from the cookies this site sets and the tools
 * its cookie banner loads, by the banner's categories: necessary, statistics and marketing. Each <h2> starts a text
 * block of the page.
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
$item = fn (string $name): string => '<li><strong>' . $this->e($name) . '</strong>: [jego pliki cookie i jak długo są przechowywane].</li>';
?>
<p>Ta polityka wyjaśnia, jakich plików cookie i podobnych technologii, takich jak pamięć przeglądarki, używa strona <?= $this->e($site) ?> (<?= $this->e($url) ?>). Pliki cookie to małe pliki, które strona zapisuje w Twojej przeglądarce. Zgodnie z art. 399 ustawy z dnia 12 lipca 2024 r. – Prawo komunikacji elektronicznej na wszystkie pliki poza niezbędnymi prosimy o Twoją zgodę.</p>

<h2>Kto za nie odpowiada</h2>
<p><?= $or($company, '[nazwa administratora]') ?>, <?= $address !== '' ? nl2br($this->e($address), false) : '[adres]' ?>, <?= $or($email, '[adres e-mail]') ?>.</p>

<h2>Niezbędne</h2>
<p>Bez nich strona nie działa, więc nie wymagają zgody.</p>
<ul>
    <li><strong><?= $this->e($cookie) ?></strong>: utrzymuje zalogowanie<?= $accounts ? ' na Twoim koncie lub' : '' ?> w panelu strony. Zapisywany tylko na stronach logowania i po zalogowaniu, usuwany po wylogowaniu lub zamknięciu przeglądarki.</li>
    <li><strong>lumos_theme</strong>: zapamiętuje jasny lub ciemny wygląd panelu strony osobom, które go zmienią; przez rok.</li>
    <?php if ($consent) : ?><li><strong>lumos-consent</strong> (pamięć przeglądarki): zapamiętuje Twój wybór w okienku cookies, dopóki go nie zmienisz lub nie wyczyścisz danych przeglądarki.</li><?php endif; ?>
</ul>
<?php if ($stats) : ?>
<p>Własne statystyki strony nie używają plików cookie ani pamięci przeglądarki.</p>
<?php endif; ?>

<?php if ($statistics) : ?>
<h2>Statystyczne</h2>
<p>Pomagają nam sprawdzać, jak korzystasz ze strony. Wczytujemy je tylko za Twoją zgodą.</p>
<ul>
    <?php if ($tools['ga4'] !== '') : ?><li><strong>Google Analytics</strong> (Google Ireland Ltd.): _ga, _ga_*; do 2 lat.</li><?php endif; ?>
    <?php if ($tools['gtm'] !== '') : ?><li><strong>Google Tag Manager</strong> (Google Ireland Ltd.): wczytuje narzędzia, które w nim ustawiliśmy: [wymień je].</li><?php endif; ?>
    <?php if ($matomo !== '') : ?><li><strong>Matomo</strong> (<?= $this->e($matomo) ?>): _pk_id, przez 13 miesięcy; _pk_ses, przez 30 minut.</li><?php endif; ?>
    <?= implode('', array_map($item, $own['statistics'])) ?>
</ul>
<?php endif; ?>

<?php if ($tools['gtm'] !== '' || $tools['pixel'] !== '' || $own['marketing'] !== []) : ?>
<h2>Marketingowe</h2>
<p>Służą do mierzenia skuteczności reklam i dopasowywania ich do Ciebie. Wczytujemy je tylko za Twoją zgodą.</p>
<ul>
    <?php if ($tools['pixel'] !== '') : ?><li><strong>Meta Pixel</strong> (Meta Platforms Ireland Ltd.): _fbp; przez 3 miesiące.</li><?php endif; ?>
    <?php if ($tools['gtm'] !== '') : ?><li>[Narzędzia marketingowe ustawione w Google Tag Managerze i ich pliki cookie.]</li><?php endif; ?>
    <?= implode('', array_map($item, $own['marketing'])) ?>
</ul>
<?php else : ?>
<h2><?= $statistics ? 'Marketingowe' : 'Statystyczne i marketingowe' ?></h2>
<p>Strona nie używa plików cookie marketingowych<?= !$statistics ? ' ani statystycznych' : '' ?>.</p>
<?php endif; ?>

<?php if ($background || $videos || $maps) : ?>
<h2>Treści z innych serwisów</h2>
<p><?= implode(' ', array_filter([
    $background ? 'Filmy z YouTube w tle niektórych sekcji wczytują się razem ze stroną.' : '',
    $videos ? 'Filmy z YouTube wczytują się dopiero, gdy je klikniesz.' : '',
    $maps ? 'Mapy Google wczytują się dopiero, gdy je klikniesz.' : '',
])) ?> Serwisy te mogą wtedy zapisywać własne pliki cookie, zgodnie z zasadami Google.</p>
<?php endif; ?>

<h2>Jak zmienić wybór</h2>
<?php if ($consent) : ?>
<p>Swoją zgodę możesz w każdej chwili zmienić lub wycofać w <a href="#cookie-settings">ustawieniach cookies</a>. Gdy ją wycofasz, usuwamy z Twojej przeglądarki pliki cookie tych narzędzi.</p>
<?php endif; ?>
<p>Pliki cookie możesz też zablokować lub usunąć w ustawieniach przeglądarki. Jeśli zablokujesz niezbędne, logowanie może nie działać.</p>
<p>Ostatnia aktualizacja: <?= $this->date($today, 'Y-m-d') ?>.</p>

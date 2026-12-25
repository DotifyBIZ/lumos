<?php

declare(strict_types=1);

/**
 * The privacy policy in Polish, drafted by PrivacyController::policy() from what this site does. Each <h2> starts a
 * text block of the page; square brackets mark what the owner fills in.
 *
 * @var \Dotify\Lumos\View $this
 * @var string $site
 * @var string $url
 * @var string $company
 * @var string $address
 * @var string $taxId
 * @var string $email
 * @var string $phone
 * @var bool $forms
 * @var bool $comments
 * @var bool $signedIn only people signed in may comment
 * @var bool $accounts
 * @var bool $stats the site's own statistics
 * @var bool $consent the cookie banner is shown
 * @var list<string> $statistics
 * @var list<string> $marketing
 * @var bool $background YouTube background videos
 * @var bool $videos
 * @var bool $maps
 * @var bool $backups
 * @var int $kept
 * @var bool $remote
 * @var int $months
 * @var int $days
 * @var string|null $today
 */
$or = fn (string $value, string $blank): string => $value !== '' ? $this->e($value) : $blank;
$after = static fn (int $n, string $one, string $many): string => $n . ' ' . ($n === 1 ? $one : $many);
$email = $or($email, '[adres e-mail]');
?>
<p>Ta polityka wyjaśnia, jakie dane osobowe zbiera strona <?= $this->e($site) ?> (<?= $this->e($url) ?>), po co, jak długo je przechowujemy i jakie masz prawa. Stosujemy rozporządzenie Parlamentu Europejskiego i Rady (UE) 2016/679 (RODO).</p>

<h2>Administrator danych</h2>
<p>Administratorem Twoich danych osobowych jest <?= $or($company, '[nazwa administratora]') ?>, <?= $address !== '' ? nl2br($this->e($address), false) : '[adres]' ?><?= $taxId !== '' ? ', NIP ' . $this->e($taxId) : '' ?>.</p>
<p>W sprawach swoich danych napisz na <?= $email ?><?= $phone !== '' ? ' lub zadzwoń: ' . $this->e($phone) : '' ?>.</p>

<h2>Odwiedziny strony</h2>
<p>Gdy otwierasz stronę, serwer odczytuje Twój adres IP i informacje o przeglądarce. Adres IP zapisujemy tylko przy logowaniu i w dzienniku zmian w panelu, by chronić stronę przed nadużyciami (art. 6 ust. 1 lit. f RODO). Adresy IP usuwamy po <?= $after($days, 'dniu', 'dniach') ?>.</p>
<?php if ($stats) : ?>
<p>Liczymy odwiedziny stron bez plików cookie. Adresu IP nie zapisujemy: przez jeden dzień odróżniamy odwiedzających po skrócie adresu i przeglądarki, tworzonym z kluczem zmienianym codziennie, więc nie da się ustalić, kto to był. Przechowujemy tylko liczby odwiedzin każdej strony w danym dniu i nazwę witryny, z której ktoś do nas trafił.</p>
<?php endif; ?>
<?php if ($forms || $comments) : ?>
<p>By chronić stronę przed spamem, przez jeden dzień przechowujemy skrót adresu IP osoby, która wysłała <?= $forms && $comments ? 'formularz lub komentarz' : ($forms ? 'formularz' : 'komentarz') ?>, bez samego adresu.</p>
<?php endif; ?>

<?php if ($forms) : ?>
<h2>Formularze</h2>
<p>Gdy wysyłasz formularz, zapisujemy to, co w nim wpiszesz, i dostajemy to w wiadomości e-mail. Używamy tych danych, by odpowiedzieć i załatwić Twoją sprawę (art. 6 ust. 1 lit. b lub f RODO). Wiadomości z formularzy usuwamy ze strony po <?= $after($months, 'miesiącu', 'miesiącach') ?>, a ze skrzynki e-mail po [okres].</p>
<?php endif; ?>

<?php if ($comments) : ?>
<h2>Komentarze</h2>
<p>Gdy dodajesz komentarz, zapisujemy Twoje imię, adres e-mail i treść komentarza. Komentarz z imieniem pokazujemy po zatwierdzeniu; adresu e-mail nigdy nie pokazujemy.<?= $signedIn ? ' Komentować mogą tylko osoby zalogowane.' : '' ?> Przechowujemy go, dopóki jest na stronie albo dopóki nie poprosisz o jego usunięcie (art. 6 ust. 1 lit. f RODO).</p>
<?php endif; ?>

<?php if ($accounts) : ?>
<h2>Konto na stronie</h2>
<p>Gdy zakładasz konto, zapisujemy Twoje imię, adres e-mail, skrót hasła (samego hasła nie znamy) oraz daty założenia konta i ostatniego logowania. Potrzebujemy ich, by prowadzić Twoje konto (art. 6 ust. 1 lit. b RODO). Przechowujemy je, dopóki masz konto. Konto niepotwierdzone w ciągu 7 dni usuwamy.</p>
<?php endif; ?>

<?php if ($consent) : ?>
<h2>Zgody na pliki cookie</h2>
<p>Gdy wybierasz w okienku cookies, na co się zgadzasz, zapisujemy losowy numer Twojej przeglądarki, Twój wybór, czas i wersję pytania. To dowód zgody, który musimy umieć przedstawić (art. 7 ust. 1 i art. 6 ust. 1 lit. c RODO). Usuwamy go po <?= $after($months, 'miesiącu', 'miesiącach') ?>.</p>
<?php endif; ?>

<?php if ($statistics !== [] || $marketing !== []) : ?>
<h2>Narzędzia zewnętrzne</h2>
<p>Tylko jeśli się zgodzisz, strona wczytuje:</p>
<ul>
    <?php if ($statistics !== []) : ?><li>narzędzia statystyczne: <?= $this->e(implode(', ', $statistics)) ?>, by sprawdzać, jak korzystasz ze strony;</li><?php endif; ?>
    <?php if ($marketing !== []) : ?><li>narzędzia marketingowe: <?= $this->e(implode(', ', $marketing)) ?>, by mierzyć skuteczność reklam i dopasowywać je do Ciebie.</li><?php endif; ?>
</ul>
<p>Podstawą jest Twoja zgoda (art. 6 ust. 1 lit. a RODO), którą możesz w każdej chwili wycofać. Dostawcy tych narzędzi mogą przekazywać dane poza Europejski Obszar Gospodarczy, w tym do USA, na podstawie decyzji Komisji Europejskiej (EU-US Data Privacy Framework) lub standardowych klauzul umownych.</p>
<?php endif; ?>

<?php if ($background || $videos || $maps) : ?>
<h2>Filmy i mapy</h2>
<?php if ($background) : ?>
<p>Niektóre sekcje strony mają w tle film z YouTube, wczytywany razem ze stroną. Google otrzymuje wtedy Twój adres IP i informacje o przeglądarce (art. 6 ust. 1 lit. f RODO).</p>
<?php endif; ?>
<?php if ($videos || $maps) : ?>
<p><?= $videos && $maps ? 'Filmy z YouTube i mapy Google wczytujemy' : ($videos ? 'Filmy z YouTube wczytujemy' : 'Mapy Google wczytujemy') ?> dopiero, gdy je klikniesz. Od tej chwili Google otrzymuje Twój adres IP i informacje o przeglądarce.</p>
<?php endif; ?>
<?php endif; ?>

<?php if ($backups) : ?>
<h2>Kopie zapasowe</h2>
<p>Raz dziennie robimy kopię zapasową strony, z jej bazą danych i przesłanymi plikami. Zostaje <?= $kept ?> najnowszych kopii, więc usunięte dane znikają z kopii po około <?= $kept ?> dniach.<?= $remote ? ' Kopie trafiają też do zewnętrznego magazynu [nazwa dostawcy], gdzie przechowujemy je przez [okres].' : '' ?></p>
<?php endif; ?>

<h2>Komu przekazujemy dane</h2>
<p>Dane mogą otrzymać tylko firmy, które pomagają nam prowadzić stronę, i tylko na nasze polecenie:</p>
<ul>
    <li>dostawca hostingu: [nazwa];</li>
    <li>dostawca poczty e-mail: [nazwa]<?= $remote || $statistics !== [] || $marketing !== [] ? ';' : '.' ?></li>
    <?php if ($remote) : ?><li>dostawca magazynu kopii zapasowych: [nazwa]<?= $statistics !== [] || $marketing !== [] ? ';' : '.' ?></li><?php endif; ?>
    <?php if ($statistics !== [] || $marketing !== []) : ?><li>dostawcy narzędzi wymienionych wyżej, jeśli się na nie zgodzisz.</li><?php endif; ?>
</ul>
<p>Nie sprzedajemy Twoich danych.</p>

<h2>Twoje prawa</h2>
<p>Masz prawo:</p>
<ul>
    <li>dostępu do swoich danych i otrzymania ich kopii;</li>
    <li>ich sprostowania;</li>
    <li>ich usunięcia;</li>
    <li>ograniczenia ich przetwarzania;</li>
    <li>ich przeniesienia;</li>
    <li>sprzeciwu wobec przetwarzania, którego podstawą jest nasz prawnie uzasadniony interes;</li>
    <li>cofnięcia zgody w każdej chwili, bez wpływu na to, co zrobiliśmy wcześniej na jej podstawie.</li>
</ul>
<p>By z nich skorzystać, napisz na <?= $email ?>. Odpowiemy w ciągu miesiąca. Możesz też złożyć skargę do Prezesa Urzędu Ochrony Danych Osobowych (ul. Stawki 2, 00-193 Warszawa).</p>
<p>Podanie danych jest dobrowolne, ale bez niektórych z nich nie możemy np. odpowiedzieć na wiadomość. Nie podejmujemy wobec Ciebie decyzji opartych wyłącznie na zautomatyzowanym przetwarzaniu.</p>

<h2>Pliki cookie</h2>
<p>Jak strona używa plików cookie, opisuje polityka cookies.</p>
<p>Ostatnia aktualizacja: <?= $this->date($today, 'Y-m-d') ?>.</p>

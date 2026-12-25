<?php

declare(strict_types=1);

/**
 * The accessibility statement (deklaracja dostępności) in Polish, in the order the act of 4 April 2019 on the digital
 * accessibility of public bodies' websites asks for, drafted by PrivacyController::policy(). Each <h2> starts a text
 * block of the page; square brackets mark what the owner fills in.
 *
 * @var \Dotify\Lumos\View $this
 * @var string $site
 * @var string $url
 * @var string $company
 * @var string $address
 * @var string $email
 * @var string $phone
 * @var string|null $published when the first page was published, UTC
 * @var string|null $today
 */
$or = fn (string $value, string $blank): string => $value !== '' ? $this->e($value) : $blank;
$company = $or($company, '[nazwa podmiotu]');
$today = $this->date($today, 'Y-m-d');
?>
<p><?= $company ?> zobowiązuje się zapewnić dostępność swojej strony internetowej zgodnie z ustawą z dnia 4 kwietnia 2019 r. o dostępności cyfrowej stron internetowych i aplikacji mobilnych podmiotów publicznych. Deklaracja dostępności dotyczy strony internetowej <?= $this->e($site) ?> (<?= $this->e($url) ?>).</p>
<ul>
    <li>Data publikacji strony internetowej: <?= $published !== null ? $this->date($published, 'Y-m-d') : '[RRRR-MM-DD]' ?>.</li>
    <li>Data ostatniej istotnej aktualizacji: [RRRR-MM-DD].</li>
</ul>

<h2>Stan dostępności cyfrowej</h2>
<p>Strona internetowa jest częściowo zgodna z ustawą z dnia 4 kwietnia 2019 r. o dostępności cyfrowej stron internetowych i aplikacji mobilnych podmiotów publicznych z powodu niezgodności lub wyłączeń wymienionych poniżej.</p>
<p>Treści niedostępne:</p>
<ul>
    <li>[treść niezgodna z wymaganiami i powód]</li>
</ul>
<p>Wyłączenia:</p>
<ul>
    <li>[np. filmy opublikowane przed 23 września 2020 r., pliki biurowe opublikowane przed 23 września 2018 r., mapy, treści stron trzecich]</li>
</ul>

<h2>Przygotowanie deklaracji dostępności</h2>
<ul>
    <li>Data sporządzenia deklaracji: <?= $today ?>.</li>
    <li>Data ostatniego przeglądu deklaracji: <?= $today ?>.</li>
</ul>
<p>Deklarację sporządzono na podstawie samooceny przeprowadzonej przez podmiot publiczny.</p>

<h2>Skróty klawiaturowe</h2>
<p>Na stronie można korzystać ze standardowych skrótów klawiaturowych przeglądarki internetowej.</p>

<h2>Informacje zwrotne i dane kontaktowe</h2>
<p>W przypadku problemów z dostępnością strony internetowej prosimy o kontakt. Osobą kontaktową jest [imię i nazwisko]. Kontaktować można się także pisząc na adres <?= $or($email, '[adres e-mail]') ?><?= $phone !== '' ? ' lub dzwoniąc pod numer ' . $this->e($phone) : '' ?>. Tą samą drogą można składać wnioski o udostępnienie informacji niedostępnej oraz żądania zapewnienia dostępności.</p>
<p>Każdy ma prawo:</p>
<ul>
    <li>zgłosić uwagi dotyczące dostępności cyfrowej strony lub jej elementu,</li>
    <li>zgłosić żądanie zapewnienia dostępności cyfrowej strony lub jej elementu,</li>
    <li>wnioskować o udostępnienie niedostępnej informacji w innej, alternatywnej formie.</li>
</ul>
<p>Żądanie musi zawierać:</p>
<ul>
    <li>dane kontaktowe osoby zgłaszającej,</li>
    <li>wskazanie strony lub elementu strony, którego dotyczy żądanie,</li>
    <li>wskazanie dogodnej formy udostępnienia informacji, jeśli żądanie dotyczy udostępnienia w formie alternatywnej informacji niedostępnej.</li>
</ul>
<p>Żądanie realizujemy niezwłocznie, nie później niż w ciągu 7 dni od jego otrzymania. Jeżeli dotrzymanie tego terminu nie jest możliwe, informujemy o tym, kiedy żądanie zostanie zrealizowane; ten termin nie może być dłuższy niż 2 miesiące od dnia wystąpienia z żądaniem. Jeżeli zapewnienie dostępności cyfrowej nie jest możliwe, możemy zaproponować alternatywny sposób dostępu do informacji.</p>

<h2>Skargi</h2>
<p>Jeżeli odmówimy realizacji żądania zapewnienia dostępności lub alternatywnego dostępu do informacji, można złożyć skargę na takie działanie. Po wyczerpaniu tej procedury można też złożyć wniosek do Rzecznika Praw Obywatelskich.</p>

<h2>Dostępność architektoniczna</h2>
<p><?= $address !== '' ? nl2br($this->e($address), false) . ': ' : '' ?>[opis dostępności budynku: wejścia, schody i windy, toalety, miejsca parkingowe, pętle indukcyjne, wejście z psem asystującym, tłumacz języka migowego].</p>

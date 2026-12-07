<?php

declare(strict_types=1);

/*
 * Polish. English is the source language, so every key is the English text.
 * To add a language, copy this file to lang/<code>.php and translate the values.
 */

return [
    '@name' => 'Polski',
    '@plural' => static fn (int $n): int => $n === 1
        ? 0
        : (($n % 10 >= 2 && $n % 10 <= 4 && ($n % 100 < 10 || $n % 100 >= 20)) ? 1 : 2),

    'Powered by Lumos' => 'Działa na Lumos',
    'Save' => 'Zapisz',
    'Lumos is not set up yet' => 'Lumos nie jest jeszcze skonfigurowany',
    'Upload is complete. Open the installer to connect the database and create the first account.'
        => 'Pliki są na serwerze. Otwórz instalator, aby połączyć bazę danych i utworzyć pierwsze konto.',
    'Page not found' => 'Nie znaleziono strony',
    'This did not work' => 'To się nie udało',
    'Something went wrong' => 'Coś poszło nie tak',
    'The error has been recorded. Reference: %s' => 'Błąd został zapisany. Numer zgłoszenia: %s',
    'Not found' => 'Nie znaleziono',
    'Forbidden' => 'Brak dostępu',
    'Method not allowed' => 'Niedozwolona metoda',
    'The form has expired. Go back, reload the page and try again.'
        => 'Formularz wygasł. Wróć, odśwież stronę i spróbuj ponownie.',
];

# Media

[In English](media.md)

Media, w sekcji Treść, to biblioteka obrazów i plików witryny. Strony, wpisy,
logo i menu wybierają z niej swoje obrazy.

## Wysyłanie plików

1. Otwórz Treść › Media.
2. Przeciągnij pliki na „Upuść pliki tutaj” albo naciśnij **Wybierz pliki**.
   Na telefonie Wybierz pliki proponuje aparat obok biblioteki zdjęć.
3. Lumos pokazuje „Wysyłanie 2 z 5”, a potem pliki w bibliotece.

Pliki możesz też wysłać z miejsca, które potrzebuje obrazu, na przykład
przez **Wybierz obraz** w edytorze stron.

Dozwolone pliki to JPG, PNG, GIF, WebP, AVIF, SVG, PDF i animacje Lottie
(JSON); plik JSON, który nie jest animacją Lottie, jest odrzucany. Największy plik
ustawia administrator w Ustawieniach, w polu „Największy plik (MB)”; ekran
pokazuje bieżący limit. Lumos sprawdza zawartość każdego pliku, a nie tylko
jego nazwę. Plik SVG jest przed zachowaniem oczyszczany, a wszystko, co mogłoby
uruchomić się jako skrypt, jest usuwane. Plik innego rodzaju jest odrzucany.

Lumos zapisuje obrazy JPG, PNG i WebP jako WebP, najlżejszy format, który
pokazuje każda przeglądarka, najwyżej 2560 pikseli na dłuższym boku, i tworzy
ich mniejsze kopie, aby strony szybciej ładowały się na telefonach. Wysyłasz
tylko jeden obraz; wysłany plik nie jest przechowywany. Zdjęcie traci miejsce,
w którym je zrobiono; plik PNG, na przykład logo, zachowuje każdy piksel. GIF,
AVIF i SVG zostają bez zmian.

Zdjęcia z iPhone’a w formacie HEIC: Safari i iPhone wysyłają je jako JPG. W innej
przeglądarce serwer przyjmie HEIC tylko wtedy, gdy potrafi go odczytać; w
przeciwnym razie zapisz zdjęcie jako JPG.

## Znajdowanie pliku

Wpisz nazwę pliku lub opis w polu **Szukaj plików**. **Nowsze** i **Starsze**
przechodzą przez listę.

## Dodawanie opisu

Kliknij plik, aby go otworzyć. Zobaczysz rozmiar, typ i miejsca, w których
plik jest używany. W polu **Opis** napisz krótkim zdaniem, co pokazuje obraz,
i naciśnij **Zapisz**. To tekst alternatywny: osoby korzystające z czytnika
ekranu słyszą go zamiast obrazu, a wyszukiwarki go czytają. Pomiń słowa „obraz
przedstawiający”. Nawet przy obrazie wyłącznie ozdobnym krótki opis jest
lepszy niż brak opisu.

Opis pliku, wysłanego przez Ciebie możesz zmienić. Zmienianie lub usuwanie
dowolnego pliku wymaga uprawnienia do zarządzania wszystkimi mediami.

## Usuwanie pliku

Otwórz plik i naciśnij **Usuń**. Lumos wymieni, gdzie jest używany, i poprosi o
potwierdzenie. Usunięcia nie można cofnąć, a strony, które używają pliku,
tracą go, więc najpierw sprawdź „Używane w”.

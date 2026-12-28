# Odczyty z telefonu

Możesz [zainstalować Meterly na ekranie głównym](pwa.md). Do przesłania zdjęcia, rozpoznania cyfr i zapisania wyniku potrzebujesz połączenia z serwerem.

1. Wejdź w **Odczyty** i wybierz **Rozpocznij odczyty**. Gdy sesja jest otwarta, możesz ją kontynuować. Dodanie pierwszego odczytu bezpośrednio z listy również rozpoczyna sesję.
2. Wybierz licznik i właściwy rejestr. Każda taryfa ma osobną pozycję.
3. Naciśnij **Zrób zdjęcie**. Po zaakceptowaniu zdjęcia w aparacie przeglądarka prześle je do rozpoznania. Dostępność tylnego aparatu zależy od przeglądarki. **Galeria** umożliwia użycie istniejącego pliku.
4. Jeśli chcesz zapisać tylko część zdjęcia, przed użyciem aparatu włącz **Kadruj przed wysłaniem**. W galerii podgląd pojawia się zawsze. Przeciągnij palcem po cyfrach wraz z ramkami, a potem wybierz **Rozpoznaj odczyt**.
5. Porównaj propozycję ze zdjęciem. Dotknij zdjęcia, żeby je powiększyć. Możesz poprawić liczbę lub wpisać ją ręcznie. Dopiero **Potwierdź odczyt** zalicza rejestr do postępu.
6. Wybierz kolejny licznik. Po powrocie do listy bez zatwierdzenia znajdziesz zdjęcie w sekcji **Do potwierdzenia**. Po ostatnim potwierdzeniu sesja zamknie się automatycznie.

## Zmiana zdjęcia

Przed potwierdzeniem odczytu w otwartej sesji wybierz **Zmień zdjęcie** pod podglądem. Zrób nowe zdjęcie albo wybierz plik z galerii. Ponowne dotknięcie **Zmień zdjęcie** zwija opcje bez wysyłania pliku. Po wysłaniu program zachowuje licznik, rejestr, sesję i czas pomiaru, a stan proponuje na podstawie nowego zdjęcia. Jeżeli nie odczyta cyfr, wpisz je ręcznie. Sprawdź stan i wybierz **Potwierdź odczyt**.

Wymiana zachowuje poprzednie zdjęcie i wynik rozpoznania w historii technicznej. W formularzu widzisz tylko aktualne zdjęcie.

## Prywatność i przechowywanie

Przeglądarka przetwarza zdjęcie przed wysyłką, ograniczając dłuższy bok do 2000 pikseli. Kadrowanie wykonuje Symfony, więc serwer otrzymuje cały przeskalowany obraz. W kadrze unikaj danych osobowych. Serwer zapisuje JPEG zaznaczonego obszaru lub całego zdjęcia, jeśli nie zaznaczono obszaru.

Nowe pliki trafiają do `var/meter-photos/`. Katalog wymaga trwałego zapisu i uwzględnienia w kopiach danych. Podgląd przez `/readings/{id}/photo` wymaga zalogowania, uprawnień do odczytów i własności danych. Caddy blokuje bezpośrednie adresy starszych zdjęć z `public/uploads/meter-photos/`. Jeśli przenosisz takie pliki na inny serwer, udostępnij je pod tą ścieżką wyłącznie kontenerowi PHP.

Nie ma automatycznego terminu usuwania zdjęć. Usunięcie wpisu odczytu nie usuwa automatycznie zdjęcia ani zapisanych prób rozpoznania.

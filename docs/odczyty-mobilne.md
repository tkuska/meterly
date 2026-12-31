# Odczyty z telefonu

Możesz [zainstalować Meterly na ekranie głównym](pwa.md). Do przesłania zdjęcia, rozpoznania cyfr i zapisania wyniku potrzebujesz połączenia z serwerem.

1. Wejdź w **Odczyty** i wybierz **Rozpocznij odczyty**. Gdy sesja jest otwarta, możesz ją kontynuować. Dodanie pierwszego odczytu bezpośrednio z listy również rozpoczyna sesję.
2. W sekcji **Wybierz licznik** znajdź właściwy rejestr. Przy każdej taryfie zobaczysz jej ostatni potwierdzony stan z jednostką, jeśli był już odczyt.
3. Wybierz **Zrób zdjęcie** albo **Galeria**. W obu przypadkach zobaczysz podgląd zdjęcia.
4. Przeciągnij palcem po zdjęciu, żeby zaznaczyć cyfry wraz z ramkami. Możesz też pozostawić cały kadr. Wybierz **Rozpoznaj odczyt**.
5. Porównaj propozycję ze zdjęciem. Lupa otwiera zapisaną wersję w nowej karcie. Możesz poprawić liczbę lub wpisać ją ręcznie. Dopiero **Potwierdź odczyt** zalicza rejestr do postępu.
6. Wybierz kolejny licznik. Po powrocie do listy bez zatwierdzenia znajdziesz zdjęcie w sekcji **Do potwierdzenia**.
7. Po ostatnim potwierdzeniu sesja pozostaje otwarta. Sprawdź wartości w sekcji **Potwierdzone** i wybierz **Zakończ sesję** pod paskiem postępu. Dopiero wtedy odczyty trafią do zestawienia zużycia.

## Sprawdzanie i poprawianie odczytów

W sekcji **Potwierdzone** wybierz **Pokaż zdjęcie**, żeby sprawdzić cyfry, lub **Edytuj odczyt**, żeby poprawić wartość. Możesz użyć przecinka lub kropki. Pod stanem licznika możesz też zmienić datę i godzinę pomiaru. Na dole formularza wybierz **Zapisz zmiany**. Korekta zachowuje zdjęcie i pierwotny wynik rozpoznania. Jeśli wpiszesz niższy stan, komunikat pod polem pokaże poprzednią potwierdzoną wartość tego rejestru wraz z jednostką.

Po zakończeniu sesji na karcie licznika zobaczysz ostatni potwierdzony odczyt. Przycisk **Edytuj odczyt** jest wtedy nieaktywny, a **Pokaż zdjęcie** nadal działa. Żeby poprawić wartość, wybierz **Archiwum** i **Otwórz ponownie**, a po korekcie ponownie zakończ sesję.

## Kadrowanie zdjęcia

W otwartej sesji wybierz **Sprawdź** albo **Edytuj odczyt**. Zaznacz kadr bezpośrednio na zdjęciu. Przeciągnij środek zaznaczenia, żeby je przesunąć, lub róg, żeby zmienić jego rozmiar. **Cały kadr** przywraca pełny obraz, a **Anuluj** cofa niezapisane zmiany. Zatwierdź wybór przyciskiem **Zapisz kadr**.

Każdy zapis kadru ponawia rozpoznawanie cyfr, również po potwierdzeniu odczytu. Jeśli pole stanu jest puste, aplikacja uzupełni je rozpoznaną liczbą. Jeśli zawiera już inną wartość, wybierz **Aktualizuj** obok propozycji, żeby przenieść ją do pola. Sprawdź liczbę i wybierz **Potwierdź odczyt** lub **Zapisz zmiany**. Dopiero wtedy zmienisz zapisany stan licznika.

Przy ponownej edycji widzisz cały obraz z zaznaczeniem ostatniego kadru. Starsze zdjęcia, dla których zapisano wyłącznie wycinek, można kadrować tylko w jego granicach.

## Zmiana zdjęcia

Przed potwierdzeniem odczytu w otwartej sesji wybierz **Zmień zdjęcie** pod podglądem. Zrób nowe zdjęcie albo wybierz plik z galerii. Ponowne dotknięcie **Zmień zdjęcie** zwija opcje bez wysyłania pliku. Po wysłaniu program zachowuje licznik, rejestr, sesję i czas pomiaru, a stan proponuje na podstawie nowego zdjęcia. Jeżeli nie odczyta cyfr, wpisz je ręcznie. Sprawdź stan i wybierz **Potwierdź odczyt**.

Wymiana zachowuje poprzednie zdjęcie i wynik rozpoznania w historii technicznej. W formularzu widzisz zdjęcie z ostatniej wymiany.

## Prywatność i przechowywanie

Przeglądarka przygotowuje pełny obraz przed wysyłką, ograniczając dłuższy bok do 2000 pikseli. Oryginałem w Meterly jest ten przesłany obraz. Unikaj danych osobowych również poza zaznaczeniem. Każdy wycinek zapisujemy w osobnym pliku JPEG. Do rozpoznania trafia wybrany kadr lub pełny obraz, jeśli nie zaznaczono wycinka.

W tabeli `meter_photo` pole `original_photo_id` łączy wycinek ze źródłem. Pola `recognition_area_*` opisują położenie i rozmiar kadru w dziesięciotysięcznych częściach szerokości i wysokości źródła. Próba rozpoznania wskazuje konkretną wersję obrazu. Przy analizie wyników uwzględnij, że po potwierdzeniu odczytu użytkownik mógł zapisać inny kadr.

Nowe pliki trafiają do `var/meter-photos/`. Katalog wymaga trwałego zapisu i uwzględnienia w kopiach danych. Podgląd przez `/readings/{id}/photo` wymaga zalogowania, uprawnień do odczytów i własności danych. Caddy blokuje bezpośrednie adresy starszych zdjęć z `public/uploads/meter-photos/`. Jeśli przenosisz takie pliki na inny serwer, udostępnij je pod tą ścieżką wyłącznie kontenerowi PHP.

Nie ma automatycznego terminu usuwania zdjęć. Usunięcie wpisu odczytu nie usuwa automatycznie zdjęcia ani zapisanych prób rozpoznania.

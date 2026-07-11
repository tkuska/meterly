# Meterly MVP architecture plan

## Cel MVP

Meterly ma umozliwiac ewidencje zuzycia wody, pradu i ciepla na podstawie odczytow licznikow fizycznych oraz licznikow wyliczanych. Odczyt powinien zaczynac sie od zdjecia licznika, przechodzic przez automatyczne rozpoznanie wartosci, a konczyc sie potwierdzeniem albo reczna korekta przez uzytkownika.

Wynik rozpoznania maszynowego nie jest oficjalnym odczytem dopoki uzytkownik go nie potwierdzi.

## Zakres funkcjonalny

1. Uzytkownik zarzadza swoimi licznikami fizycznymi.
2. Licznik fizyczny moze miec jeden albo wiele rejestrow, na przyklad taryfy energii.
3. Rejestr przechowuje jednostke, precyzje i semantyke pomiaru.
4. Odczyty moga byc grupowane w sesje odczytowa reprezentujaca okres rozliczeniowy lub wspolny moment raportowania.
5. Uzytkownik robi albo przesyla zdjecie licznika.
6. Symfony zapisuje zdjecie, tworzy probe rozpoznania i wysyla zadanie do Messenger.
7. Handler Messenger wywoluje wewnetrzny serwis Python przez interfejs domenowy Symfony.
8. Python zwraca kandydatow, surowy wynik, wartosc znormalizowana, confidence oraz metadane modelu.
9. Uzytkownik potwierdza kandydata albo wpisuje wartosc recznie.
10. System zachowuje pierwotny wynik maszynowy oraz finalna wartosc potwierdzona.
11. Potwierdzone odczyty sluza do obliczania zuzycia.
12. Uzytkownik konfiguruje relacje licznik glowny -> podliczniki.
13. Relacje tworza skierowany graf acykliczny, nie stale typy MAIN/SUBMETER.
14. Dla uzgodnionego okresu system porownuje zuzycie licznika glownego z suma podlicznikow.
15. Liczniki wirtualne sa wyliczane z komponentow i wspolczynnikow, na przyklad `MAIN * 1 + SUB_A * -1`.

## Encje

### Meter

Fizyczne urzadzenie pomiarowe nalezace do uzytkownika.

Pola kluczowe:

- `id`
- `ownerId`: login uzytkownika z Symfony Security `in_memory`
- `name`
- `utilityType`: `WATER`, `ELECTRICITY`, `HEAT`, `GAS`
- `serialNumber`
- `location`
- `createdAt`
- `updatedAt`

### MeterRegister

Mierzalny kanal licznika fizycznego.

Pola kluczowe:

- `id`
- `meter`
- `name`
- `unit`
- `scale`
- `kind`
- `isActive`

### ReadingSession

Logiczna grupa odczytow dla okresu albo skoordynowanego zdarzenia.

Pola kluczowe:

- `id`
- `ownerId`: login uzytkownika z Symfony Security `in_memory`
- `name`
- `periodStart`
- `periodEnd`
- `createdAt`

### MeterPhoto

Zapisane zdjecie zrodlowe.

Pola kluczowe:

- `id`
- `ownerId`: login uzytkownika z Symfony Security `in_memory`
- `register`
- `session`
- `storagePath`
- `mimeType`
- `size`
- `sha256`
- `uploadedAt`

### RecognitionAttempt

Jedna proba automatycznego rozpoznania zdjecia.

Pola kluczowe:

- `id`
- `photo`
- `status`: `PENDING`, `PROCESSING`, `SUCCEEDED`, `FAILED`
- `provider`
- `modelName`
- `modelVersion`
- `rawResult`
- `errorMessage`
- `startedAt`
- `finishedAt`

### RecognitionCandidate

Kandydat wartosci zwrocony przez rozpoznawanie.

Pola kluczowe:

- `id`
- `attempt`
- `rawValue`
- `normalizedValue`
- `confidence`
- `rank`

### MeterReading

Odczyt reviewable albo oficjalnie potwierdzony dla jednego rejestru.

Pola kluczowe:

- `id`
- `register`
- `session`
- `photo`
- `recognitionCandidate`
- `status`: `NEEDS_REVIEW`, `CONFIRMED`, `REJECTED`
- `recognizedValue`
- `recognizedConfidence`
- `confirmedValue`
- `wasCorrected`
- `measuredAt`
- `confirmedAt`
- `confirmedBy`

### MeterRelation

Skierowana relacja parent -> child miedzy licznikami albo rejestrami, zaleznie od przyjetej szczegolowosci bilansowania.

Pola kluczowe:

- `id`
- `parentRegister`
- `childRegister`
- `validFrom`
- `validTo`
- `createdAt`

### CalculatedMeter

Wirtualny licznik wyliczany z komponentow.

Pola kluczowe:

- `id`
- `ownerId`: login uzytkownika z Symfony Security `in_memory`
- `name`
- `unit`
- `isActive`

### CalculatedMeterComponent

Jeden skladnik licznika wyliczanego.

Pola kluczowe:

- `id`
- `calculatedMeter`
- `sourceRegister`
- `sourceCalculatedMeter`
- `coefficient`
- `position`

### BalanceEvaluation

Wynik porownania licznika nadrzednego z podlicznikami dla sesji lub okresu.

Pola kluczowe:

- `id`
- `parentRegister`
- `session`
- `parentConsumption`
- `childrenConsumption`
- `remainder`
- `status`: `OK`, `INCOMPLETE`, `WARNING`, `INCONSISTENT`
- `details`
- `evaluatedAt`

## Wartosci i arytmetyka

Wartosci licznikow, confidence, wspolczynniki i zuzycie musza byc przechowywane jako dokladne wartosci dziesietne. Kod PHP nie powinien uzywac `float` do obliczen domenowych.

Rekomendowany sposob:

- przechowywanie w Doctrine jako `decimal` i reprezentacja w PHP jako string albo value object,
- operacje przez biblioteke dziesietna albo jawny value object,
- porownania i odejmowanie bez konwersji do binarnego float.

## Workflow odczytu

```text
wybor licznika/rejestru
-> zdjecie albo upload
-> MeterPhoto
-> RecognitionAttempt(PENDING)
-> Messenger
-> Python recognition service
-> RecognitionCandidate[]
-> MeterReading(NEEDS_REVIEW)
-> potwierdzenie albo korekta
-> MeterReading(CONFIRMED)
-> przeliczenie zuzycia, bilansu i licznikow wirtualnych
```

## Granice odpowiedzialnosci

Symfony odpowiada za:

- uzytkownikow i autoryzacje,
- konfiguracje licznikow,
- relacje licznikow,
- oficjalne odczyty,
- potwierdzenia i korekty,
- zuzycie,
- bilanse,
- liczniki wirtualne,
- persystencje i UI.

Python odpowiada za:

- walidacje i dekodowanie obrazu,
- preprocessing,
- OCR albo model vision,
- kandydatow wartosci,
- confidence,
- diagnostyke modelu.

Python nie moze decydowac, czy odczyt jest oficjalny.

## Uzytkownicy i ownership

MVP nie przewiduje encji `User`. Uzytkownicy sa konfigurowani przez Symfony Security `in_memory`, a pola `ownerId`, `confirmedById` i podobne przechowuja login uzytkownika zwrocony przez komponent Security.

Konsekwencje:

- encje domenowe nie maja relacji Doctrine do uzytkownika,
- kontrolery i serwisy aplikacyjne musza filtrowac dane po loginie aktualnego uzytkownika,
- zmiana loginu w konfiguracji wymaga migracji albo aktualizacji danych wlascicielskich,
- login jest identyfikatorem technicznym wlasciciela, nie tylko etykieta wyswietlana w UI.

## Serwisy aplikacyjne

Proponowane serwisy Symfony:

- `MeterRegistrationService`
- `ReadingSessionService`
- `MeterPhotoStorage`
- `CreateRecognitionAttemptService`
- `MeterReadingRecognizerInterface`
- `PythonMeterReadingRecognizer`
- `RecognitionResultRecorder`
- `ConfirmMeterReadingService`
- `ConsumptionCalculator`
- `MeterTopologyService`
- `BalanceEvaluationService`
- `CalculatedMeterEvaluationService`

## Messenger

Wiadomosc:

- `RecognizeMeterPhotoMessage`

Handler:

- laduje swiezy `RecognitionAttempt`,
- sprawdza status, aby uniknac podwojnego przetwarzania,
- oznacza probe jako `PROCESSING`,
- wywoluje `MeterReadingRecognizerInterface`,
- zapisuje kandydatow i surowy wynik,
- tworzy albo aktualizuje odczyt w stanie `NEEDS_REVIEW`,
- w razie bledu zapisuje `FAILED` i informacje diagnostyczna.

Handler nie potwierdza odczytu automatycznie.

## Kontrolery i UI

Minimalne ekrany:

- lista licznikow,
- formularz licznika i rejestrow,
- konfiguracja relacji parent -> child,
- lista sesji odczytowych,
- mobilny ekran dodania zdjecia,
- ekran oczekiwania na rozpoznanie,
- ekran review: kandydat, confidence, pole korekty, potwierdzenie,
- widok zuzycia i bilansu,
- konfiguracja licznika wirtualnego.

Kontrolery powinny tylko autoryzowac, mapowac wejscie, wywolywac serwisy i zwracac odpowiedz.

## Reguly domenowe

- Nie wolno tworzyc relacji licznika z samym soba.
- Nie wolno tworzyc cykli w topologii.
- Nie wolno tworzyc duplikatow aktywnej relacji.
- Bilans musi byc liczony dla zgodnej sesji albo zgodnego okresu.
- Ujemne normalne zuzycie jest niedozwolone bez jawnej obslugi resetu, wymiany albo rollover.
- Ujemny wynik bilansu nie usuwa danych, tylko tworzy wynik `INCONSISTENT`.
- Licznik wirtualny nie jest licznikiem fizycznym.
- Formuly licznikow wirtualnych sa deklaratywne, bez `eval()`.

## Testy MVP

Priorytet:

- parsowanie i arytmetyka decimal,
- wybor poprzedniego potwierdzonego odczytu,
- zuzycie normalne i odczyt nizszy niz poprzedni,
- potwierdzenie i korekta rozpoznanego odczytu,
- idempotencja handlera rozpoznawania,
- self-link i cykle w topologii,
- bilans z brakujacymi podlicznikami,
- bilans z ujemnym remainder,
- wyliczenie licznika wirtualnego z dodatnimi i ujemnymi wspolczynnikami,
- autoryzacja dostepu do licznikow i zdjec.

## Otwarte decyzje

1. Czy bilansowac relacje na poziomie `Meter`, czy precyzyjniej na poziomie `MeterRegister`. Dla wielu taryf bezpieczniejszy jest poziom rejestru.
2. Jak modelowac reset, wymiane licznika i rollover. Bez tego nizszy odczyt powinien wymagac recznej klasyfikacji.
3. Czy odczyt `NEEDS_REVIEW` ma istniec jako `MeterReading`, czy jako osobny obiekt review. MVP moze uzyc `MeterReading` ze statusem, ale trzeba pilnowac, aby tylko `CONFIRMED` byl oficjalny.
4. Jak dlugo przechowywac zdjecia i surowe payloady providerow.
5. Czy recognition ma miec wiele prob dla jednego zdjecia/modelu oraz jak wybierac probe aktywna.

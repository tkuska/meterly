# Rozpoznawanie wskazań

Z katalogu głównego projektu uruchom usługę i testy:

```sh
docker compose up -d --build recognition
docker compose run --rm --no-deps -T recognition python -B -m unittest discover -s tests -v
```

Testy generują obrazy w pamięci. Korzystają z lokalnego Tesseracta i nie wymagają zdjęć użytkowników.

## Jak odczytać wynik

Endpoint `POST /v1/recognize` przyjmuje zdjęcie w polu `image`. Symfony przekazuje już wykadrowany obraz. Zaznaczenie powinno obejmować wszystkie cyfry z ramkami, łącznie z czerwonymi. W przypadku LCD warto zaznaczyć samą liczbę bez jednostki i kodu taryfy.

Wersja `5-meterly-2` szuka jednego rzędu 4–12 regularnych okienek. Detektor korzysta z kierunku krawędzi i rozstawu bębenków. Przyjmuje, że czerwone cyfry na końcu po czarnych oznaczają część ułamkową. Gdy nie wykryje okienek, próbuje odczytać pojedynczą liczbę z widocznym separatorem lub liczbę całkowitą. Wymaga co najmniej dwóch zgodnych wyników OCR. Brak wyniku oznacza konieczność ręcznego odczytu.

- `ocr_text` zawiera tekst wybranego przebiegu Tesseracta, który może pomijać zera rozpoznane osobno po kształcie.
- `raw_value` zawiera zapis wskazania z odtworzonymi zerami i separatorem. `normalized_value` jest dokładną wartością dziesiętną.
- `confidence` to ocena wybranego tekstu przez Tesseract w skali 0–1. Nie ocenia lokalizacji okienek ani położenia przecinka. Wartość wymaga potwierdzenia przez użytkownika.

## Ocena kolejnych zmian

Porównuj pierwszego kandydata z ręcznie potwierdzoną wartością. Raportuj osobno poprawne, błędne i puste wyniki, czas odpowiedzi oraz pomyłki separatora. Rozdziel wyniki według modelu urządzenia, wersji algorytmu i rodzaju kadru. Wszystkie wycinki danego zdjęcia trzymaj w tej samej grupie. Do oceny uogólnienia użyj innych urządzeń niż do dostrajania. Nie dodawaj prywatnych zdjęć ani numerów seryjnych do repozytorium.

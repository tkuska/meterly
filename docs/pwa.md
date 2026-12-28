# Meterly na telefonie

## Instalacja

Po wdrożeniu otwórz **https://meterly.site** w przeglądarce telefonu. Na ekranie logowania wybierz **Zainstaluj**. Po zalogowaniu ten sam przycisk znajdziesz w rozwijanym menu. Jeśli przeglądarka nie pokazuje przycisku, skorzystaj z jej menu.

- **Android** — w [Chrome](https://support.google.com/chrome/answer/9658361?hl=pl&co=GENIE.Platform%3DAndroid) wybierz **⋮ → Dodaj do ekranu głównego → Zainstaluj**.
- **iPhone** — w [Safari](https://support.apple.com/pl-pl/guide/iphone/iphea86e5236/ios) wybierz **Udostępnij → Do ekranu głównego**. Jeśli widzisz przełącznik **Otwórz jako aplikację www**, włącz go. Stuknij **Dodaj**.

Uruchom Meterly z ikony. Przy pierwszym uruchomieniu może być potrzebne ponowne logowanie. Po zalogowaniu przejdziesz do listy liczników. Na telefonach obsługujących skróty aplikacji przytrzymaj ikonę i wybierz **Odczyty**. [Instrukcja robienia zdjęć i potwierdzania odczytów](odczyty-mobilne.md).

Do pracy z licznikami potrzebne jest połączenie z serwerem. Po pierwszym otwarciu online aplikacja może wyświetlić ekran **Brak połączenia** z przyciskiem **Spróbuj ponownie**. Service worker zapisuje w Cache Storage tylko `/offline.html`. Nie przechowuje zdjęć, stron użytkownika ani formularzy i nie ponawia wysyłki. Jeśli połączenie zerwie się podczas zapisu, po powrocie sieci sprawdź listę odczytów przed kolejną próbą.

## Wdrożenie na OVHcloud

Użyj [GitHub Actions i SSH](deploy.md), aby wdrażać po przejściu testów na `main`. W tym wariancie ustawienia serwera przygotowuje `./docker/deploy.sh init`. Pomiń poniższe polecenia ręcznego uruchomienia, ponieważ oba warianty korzystają z tych samych nazw wolumenów.

## Alternatywne wdrożenie ręczne

Wariant [compose.prod.yaml](../compose.prod.yaml) działa samodzielnie jako projekt `meterly-prod`. Używa PHP w trybie produkcyjnym i osobnych wolumenów. Na nowym serwerze tworzy pustą bazę. Uruchomienie nie przeniesie lokalnych odczytów ani zdjęć. Zachowaj kopie bazy i plików przed ewentualnym przenoszeniem danych.

1. Przygotuj serwer z Dockerem, wtyczką Docker Compose z obsługą `start_interval` i kopią projektu. Polecenia wykonuj w katalogu głównym projektu na serwerze. Nie wystawiaj publicznie środowiska deweloperskiego na porcie 8080.
2. Sprawdź rejestrację i delegację domeny. U operatora DNS ustaw rekord **A** dla `meterly.site` na publiczny adres IPv4 serwera. Rekord **AAAA** dodaj tylko przy działającym IPv6 na tym samym serwerze.
3. Udostępnij Caddy porty **80 i 443 TCP**. UDP 443 służy do HTTP/3. Jeśli porty są zajęte przez inny serwer WWW, uzgodnij obsługę domeny przed uruchomieniem. [Caddy automatycznie uzyska i odnowi certyfikat](https://caddyserver.com/docs/automatic-https) oraz przekieruje HTTP na HTTPS. Baza, PHP-FPM i OCR pozostają wewnątrz sieci Compose.
4. Ustaw długie, unikalne hasło dla istniejącego loginu `tomek`. Skrypt poprosi o nie dwukrotnie. Tworzy prywatny plik `.env.prod.local` z hashem hasła, sekretem Symfony i losowym hasłem PostgreSQL. Zachowaj bezpieczną kopię tego pliku. Jest pomijany przez Git i Docker podczas budowy.

```bash
bash docker/init-production.sh
docker compose --env-file .env.prod.local -f compose.prod.yaml config --quiet
docker compose --env-file .env.prod.local -f compose.prod.yaml build
docker compose --env-file .env.prod.local -f compose.prod.yaml up -d --no-build --wait
```

Domena domyślna to `meterly.site`. Jeśli wybierzesz inny adres, przed uruchomieniem dopisz w `.env.prod.local` zmienną `METERLY_DOMAIN` z samą nazwą domeny i odpowiednio zmień ustawienia DNS.

W trakcie startu usługa `migrations` wykonuje migracje. Jej zakończenie kodem 0 oznacza powodzenie. Po aktualizacji kodu ponów budowę i uruchomienie z tym samym plikiem ustawień. Wykonuj kopie PostgreSQL i wolumenu `meter_photos`. Zachowaj `caddy_data` z certyfikatami. Usuwanie wolumenów usuwa dane.

## Sprawdzenie po wdrożeniu

```bash
docker compose --env-file .env.prod.local -f compose.prod.yaml ps -a
docker compose --env-file .env.prod.local -f compose.prod.yaml logs --tail=50 web
curl -fsSI https://meterly.site/login
curl -fsSI https://meterly.site/manifest.webmanifest
curl -fsSI https://meterly.site/sw.js
```

Wszystkie trzy adresy powinny zwrócić HTTP 200 bez ostrzeżenia o certyfikacie. Manifest powinien mieć typ `application/manifest+json`, a skrypt typ JavaScript. Sprawdź w telefonie uruchomienie z ikony, logowanie i ponowne otwarcie po wylogowaniu.

Do testów na komputerze nadal służy `http://localhost:8080`. Na telefonie `localhost` oznacza sam telefon. [Instalacja PWA wymaga HTTPS poza lokalnymi wyjątkami przeglądarki](https://developer.mozilla.org/en-US/docs/Web/Progressive_web_apps/Guides/Making_PWAs_installable).

## Testy w repozytorium

W środowisku testowym z osobną bazą uruchom `php bin/phpunit tests/Controller/ProgressiveWebAppTest.php`. Testy sprawdzają manifest, ikony, przycisk instalacji i wymagane logowanie. Zasady obsługi żądań i pamięci podręcznej sprawdzisz przez `node tests/pwa/service-worker.test.mjs` bez instalowania pakietów npm.

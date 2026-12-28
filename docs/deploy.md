# Meterly na OVHcloud przez GitHub Actions i SSH

[Workflow Meterly](../.github/workflows/meterly.yml) uruchamia testy dla pull requestów do `main` i po każdym pushu na `main`. Po udanych testach na `main` GitHub Actions otwiera połączenie SSH i przekazuje serwerowi identyfikator commita. OVHcloud pobiera tę wersję z GitHuba, buduje obrazy, wykonuje migracje i sprawdza działanie aplikacji przez HTTPS.

## 1. Przygotuj serwer

Wariant dla jednego [VPS](https://www.ovhcloud.com/pl/vps/os/vps-docker/) lub [instancji Public Cloud](https://docs.ovhcloud.com/pl/guides/public-cloud/compute/getting-started) z Linuksem, np. Ubuntu. Potrzebujesz konta z dostępem do Dockera i zapisem w katalogu domowym. Sam dostęp SSH na hostingu współdzielonym może być niewystarczający.

- Zainstaluj [Docker Engine z Compose i Buildx](https://docs.docker.com/engine/install/ubuntu/), Git, OpenSSH, Bash, curl, tar, gzip, diff i flock. Użyj osobnego konta, np. `deploy`. Musi móc uruchomić `docker info` bez sudo. [Dostęp do grupy docker daje uprawnienia administratora hosta](https://docs.docker.com/engine/install/linux-postinstall/).
- Skieruj DNS `meterly.site` na serwer. Udostępnij porty 80 i 443 TCP dla Caddy, opcjonalnie 443 UDP. Port SSH musi być osiągalny z komputera administratora i runnera GitHub Actions. Przy zaporze ograniczonej do Twojego IP użyj runnera z dozwolonym adresem. Baza i OCR nie potrzebują publicznych portów.
- Użyj jednego sposobu zarządzania projektem `meterly-prod`. Jeśli masz już produkcję uruchomioną ręcznie, najpierw przygotuj kopię i plan przejęcia istniejących danych. Skrypt nie przejmie samodzielnie obcych wolumenów. Nowy projekt startuje z pustą bazą.

### Dwa kierunki SSH

| Połączenie | Klucz prywatny | Klucz publiczny |
|---|---|---|
| Serwer pobiera kod z GitHuba | Na serwerze OVHcloud u użytkownika `deploy` | [Deploy keys repozytorium](https://github.com/tkuska/meterly/settings/keys), wystarczy odczyt |
| GitHub Actions zleca wdrożenie | Sekret `OVH_SSH_PRIVATE_KEY` | W `~/.ssh/authorized_keys` tego samego użytkownika na serwerze, z ograniczeniem do skryptu wdrożeniowego |

Aktualny [Deploy Key](https://docs.github.com/en/authentication/connecting-to-github-with-ssh/managing-deploy-keys) możesz zachować. Do administracji używaj swojego dotychczasowego klucza SSH.

Na serwerze zalogowanym jako `deploy` sprawdź odczyt gałęzi. Jeśli klucz prywatny serwera ma niestandardową nazwę, wskaż go przez `IdentityFile` dla hosta `github.com` w `~/.ssh/config`. Przy pierwszym połączeniu porównaj odcisk z [oficjalnymi odciskami GitHuba](https://docs.github.com/en/authentication/keeping-your-account-and-data-secure/githubs-ssh-key-fingerprints). Dostęp musi działać bez pytań o hasło po wylogowaniu administratora.

```bash
git ls-remote --exit-code git@github.com:tkuska/meterly.git refs/heads/main
```

## 2. Skonfiguruj serwer ze swojego komputera

W `~/.ssh/config` na swoim komputerze ustaw alias dla **własnego konta administrującego wdrożeniem**. Podstaw publiczny adres, użytkownika serwera i ścieżkę do swojego klucza.

```sshconfig
Host meterly-ovh
    HostName 203.0.113.10
    User deploy
    Port 22
    IdentityFile ~/.ssh/id_ed25519
    IdentitiesOnly yes
```

Jeśli logujesz się jako `ubuntu` kluczem RSA, ustaw odpowiednio `User ubuntu` i `IdentityFile ~/.ssh/id_rsa`. Przed pierwszym `ssh meterly-ovh` porównaj odcisk klucza hosta z wynikiem `ssh-keygen -lf /etc/ssh/ssh_host_ed25519_key.pub` w zaufanej konsoli OVHcloud. Po zapisaniu poprawnego klucza hosta w `known_hosts` skrypty używają ścisłej weryfikacji.

Gdy w terminalu pojawi się `Enter passphrase for key`, wpisz lokalne hasło klucza wskazanego przez `IdentityFile`. Podczas wpisywania nie zobaczysz znaków. Skrypt loguje się wyłącznie kluczem. Bez terminala działa w [trybie nieinteraktywnym](https://man.openbsd.org/ssh_config#BatchMode).

Polecenie `init` nawiązuje kilka połączeń. Jeśli chcesz wpisać hasło tylko raz, możesz wcześniej [dodać klucz na godzinę do agenta SSH](https://man.openbsd.org/ssh-add#t) w tym samym terminalu. Dopasuj ścieżkę do `IdentityFile`.

```bash
if [[ -z ${SSH_AUTH_SOCK:-} ]]; then eval "$(ssh-agent -s)"; fi
ssh-add -t 1h ~/.ssh/id_rsa
```

W katalogu projektu na swoim komputerze, w Bash lub WSL, wykonaj kontrolę serwera.

```bash
./docker/deploy.sh check
```

Jeżeli `check` wyświetli `Przed wdrożeniem użyj init.`, utwórz ustawienia. Jeżeli już istnieją, pomiń ten krok.

```bash
./docker/deploy.sh init
```

Utwórz osobny klucz dla GitHub Actions na **swoim komputerze**. Jeżeli masz już tę parę kluczy, pomiń `ssh-keygen`. Nie nadpisuj istniejącego klucza. Opcja `-N ''` pozwala runnerowi użyć klucza bez interaktywnego pytania o hasło.

```bash
ssh-keygen -t ed25519 -N '' -C meterly-actions -f ~/.ssh/meterly-actions
./docker/deploy.sh github ~/.ssh/meterly-actions.pub
```

- `init` zapyta dwukrotnie o nowe hasło do konta Meterly `tomek`. Na serwerze utworzy `~/meterly/shared/.env.prod.local` z hashem hasła, sekretem Symfony i hasłem PostgreSQL. Zachowaj jego zaszyfrowaną kopię. Ponowne wywołanie nie nadpisze ustawień.
- `github` odczytuje identyfikator repozytorium z lokalnego `origin`, sprawdza dostęp do `main` z serwera i instaluje [ograniczone polecenie SSH](https://man.openbsd.org/sshd.8#AUTHORIZED_KEYS_FILE_FORMAT). Ten klucz może wyłącznie zlecić wdrożenie aktualnego commita `main`. Polecenie wyświetli też publiczny wpis do `OVH_SSH_KNOWN_HOSTS`.
- Po zmianie [skryptu odbierającego](../docker/github-deploy.sh) powtórz polecenie `github` z tym samym plikiem `.pub`. Wpis nie zostanie dodany drugi raz. Przy rotacji klucza usuń także poprzedni wpis `meterly-actions` z `authorized_keys`.

### Gdy `check` zatrzymuje się na Dockerze

Jeśli widzisz `permission denied` przy `/var/run/docker.sock`, sprawdź z komputera administratora, kto ma dostęp do gniazda.

```bash
ssh meterly-ovh 'id -nG && ls -l /var/run/docker.sock'
```

Jeśli gniazdo należy do grupy `docker` i grupa ma prawo zapisu, możesz [dodać do niej zaufane konto wdrożeniowe](https://docs.docker.com/engine/install/linux-postinstall/). To daje uprawnienia równoważne `root` na serwerze. Nie udostępniaj gniazda wszystkim użytkownikom. Po zmianie grup uruchom `check` w nowej sesji SSH.

```bash
ssh -t meterly-ovh 'sudo usermod -aG docker "$(id -un)"'
./docker/deploy.sh check
```

Przy `unknown command: docker compose` lub `docker buildx` dobierz wtyczki do zainstalowanego klienta. Na Ubuntu `check` próbuje odczytać nazwę pakietu poleceniem `dpkg-query -S "$(command -v docker)"`. Po `sudo apt-get update` wykonaj **jedno** polecenie instalacyjne na serwerze.

| Pakiet klienta | Polecenie na serwerze |
|---|---|
| `docker.io` lub `docker-cli` z Ubuntu | `sudo apt-get install --no-remove docker-compose-v2 docker-buildx` |
| `docker-ce-cli` z [repozytorium Dockera](https://docs.docker.com/engine/install/ubuntu/) | `sudo apt-get install --no-remove docker-compose-plugin docker-buildx-plugin` |

Jeśli klient pochodzi z innego źródła, sprawdź w nim dostępność wtyczek. Ponów lokalnie `./docker/deploy.sh check`. Przed `init` powinny być widoczne wersje Docker Engine, Compose i Buildx oraz wolne miejsce na dysku.

## 3. Ustaw GitHub Actions

W [Settings → Environments](https://github.com/tkuska/meterly/settings/environments) utwórz `production`. Wybierz **Deployment branches and tags → Selected branches and tags** i dodaj regułę typu **Branch** dla `main`. Aby automatyzacja działała bez ręcznego zatwierdzania, pomiń **Required reviewers**. Chroń gałąź `main` przed niekontrolowanymi zmianami, zwłaszcza w workflow i skryptach wdrożeń.

| Miejsce w `production` | Nazwa | Wartość |
|---|---|---|
| Environment variables | `OVH_SSH_HOST` | IP lub nazwa hosta SSH, bez `https://` i bez nazwy użytkownika |
| Environment variables | `OVH_SSH_USER` | Użytkownik, dla którego wykonano `init` i `github`, np. `deploy` |
| Environment variables | `OVH_SSH_PORT` | Opcjonalny numer portu SSH, domyślnie `22` |
| Environment secrets | `OVH_SSH_PRIVATE_KEY` | Pełna zawartość pliku `~/.ssh/meterly-actions` wraz z liniami BEGIN i END |
| Environment secrets | `OVH_SSH_KNOWN_HOSTS` | Wiersz `meterly-ovh ssh-ed25519 AAAA…` wypisany przez `github`. Alias jest stały również przy porcie innym niż 22 |

### Jak uzupełnić oba sekrety

W środowisku `production` wybierz **Environment secrets → Add environment secret** osobno dla każdego wpisu. W polu **Name** wpisz nazwę sekretu, w **Value** wklej samą wartość. Zapisz przyciskiem **Add secret**. [Instrukcja GitHub](https://docs.github.com/en/actions/how-tos/deploy/configure-and-manage-deployments/manage-environments)

**`OVH_SSH_KNOWN_HOSTS`** pozwala runnerowi rozpoznać serwer OVH. Po udanym `./docker/deploy.sh github ~/.ssh/meterly-actions.pub` skopiuj tylko cały wiersz zaczynający się od `meterly-ovh ssh-ed25519 `. Zachowaj alias, bo workflow ustawia `HostKeyAlias=meterly-ovh`. Plik `meterly-actions.pub` identyfikuje klienta i nie nadaje się do tego pola.

Jeśli wynik zniknął z terminala, odtwórz go w **zaufanej konsoli serwera OVH**. Poniższe polecenie odczytuje publiczny klucz hosta i pozwala także porównać wynik ze skryptem.

```bash
awk 'NR == 1 {print "meterly-ovh", $1, $2}' /etc/ssh/ssh_host_ed25519_key.pub
```

Jeżeli wartości się różnią, sprawdź tożsamość hosta przed wdrożeniem. Nie wyłączaj weryfikacji klucza hosta.

**`OVH_SSH_PRIVATE_KEY`** umożliwia runnerowi zalogowanie się ograniczonym kluczem wdrożeniowym. Użyj pliku `~/.ssh/meterly-actions` bez rozszerzenia `.pub`. Zachowaj wszystkie linie od `-----BEGIN OPENSSH PRIVATE KEY-----` do `-----END OPENSSH PRIVATE KEY-----` włącznie. Osobisty klucz administracyjny i Deploy Key do pobierania kodu pozostają poza tym sekretem.

Klucz prywatny możesz wgrać bez kopiowania go do schowka za pomocą [GitHub CLI](https://cli.github.com/manual/gh_secret_set) po zalogowaniu.

```bash
gh secret set OVH_SSH_PRIVATE_KEY --env production --repo tkuska/meterly < ~/.ssh/meterly-actions
```

Jeżeli używasz WSL i formularza w przeglądarce, na prywatnym komputerze z wyłączoną historią i synchronizacją schowka skopiuj klucz bez wypisywania go w terminalu.

```bash
clip.exe < ~/.ssh/meterly-actions
```

Wklej zawartość do **Value** i zapisz sekret. Następnie zastąp zawartość schowka poleceniem `printf ' ' | clip.exe`.

Nie wklejaj kluczy prywatnych do czatu ani repozytorium. Hasła aplikacji i bazy pozostają na serwerze. Jeśli przy prywatnym repozytorium [Twój plan GitHub nie obsługuje Environments](https://docs.github.com/en/actions/how-tos/deploy/configure-and-manage-deployments/manage-environments), możesz użyć [sekretów repozytorium](https://github.com/tkuska/meterly/settings/secrets/actions) oraz [zmiennych repozytorium](https://github.com/tkuska/meterly/settings/variables/actions) i usunąć blok `environment` z zadania `deploy`. Ten wariant ma słabszą izolację sekretów między gałęziami.

## 4. Uruchom i sprawdź

Wypchnij do `main` zmiany kodu, w tym `.github/workflows/meterly.yml`, `docker/`, `compose.prod.yaml`, pliki PWA i testy. Przed commitem sprawdź `git diff --cached --name-only`. Nie wysyłaj arkusza odczytów, zdjęć ani lokalnych ustawień. W repozytorium znajdzie się każdy zatwierdzony plik, nawet jeśli nie trafia do obrazu.

W [Actions → Meterly CI/CD](https://github.com/tkuska/meterly/actions/workflows/meterly.yml) zobaczysz trzy równoległe zadania. Każde musi się powieść.

1. Budowa obrazów PHP i Caddy, migracje na tymczasowym PostgreSQL, walidacja Symfony oraz PHPUnit. Sprawdzane jest mapowanie Doctrine. Porównanie całego schematu jest pominięte ze względu na wcześniejsze różnice względem migracji.
2. Testy Pythona i Tesseract w obrazie OCR bez dostępu do sieci.
3. Testy PWA, ShellCheck oraz próby wdrożenia i powrotu do poprzedniej wersji.

Pull request kończy się na testach. Po pushu na `main` następne zadanie przekazuje przez SSH `deploy <SHA>`. Serwer odrzuci spóźnione żądanie, zbuduje obrazy pod osobnymi tagami i przy aktualizacji wykona zrzut PostgreSQL przed migracjami. Po starcie sprawdzi bazę, logowanie, manifest i service workera przez HTTPS na lokalnym Caddy. Zamiana kontenerów może oznaczać krótką przerwę. Z zewnątrz sprawdź też adres **https://meterly.site/login** i [instalację PWA](pwa.md).

Po uzupełnieniu brakujących ustawień możesz użyć [Run workflow](https://docs.github.com/en/actions/how-tos/manage-workflow-runs/manually-run-a-workflow) dla `main`. Uruchomi to testy od nowa i po sukcesie ponowi wdrożenie.

## Obsługa i awarie

```bash
./docker/deploy.sh status
./docker/deploy.sh backup
./docker/deploy.sh rollback
```

- `status` pokazuje kontenery i wydania w `~/meterly`. `current` oznacza ostatnie sprawdzone wydanie, `previous` poprzednie, a `pending` niedokończoną próbę. Po błędzie sprawdzenia HTTPS nowa wersja może już obsługiwać ruch.
- `backup` zapisuje `db.dump` i `photos.tar.gz` w oddzielnym katalogu `~/meterly/backups/` na VPS. Automatyczny zrzut przed zmianą wersji obejmuje samą bazę. Przenoś kopie także poza serwer. Monitoruj miejsce na obrazy, wydania i kopie.
- `rollback` przełącza obrazy przy identycznych plikach migracji. Zachowuje dane i nie cofa SQL. Jeśli migracje się różnią, przygotuj poprawkę zgodną z aktualną bazą i wypchnij ją przez pipeline. Nie usuwaj wolumenów bazy, zdjęć ani certyfikatów.

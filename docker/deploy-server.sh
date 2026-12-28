#!/usr/bin/env bash
# Administrative commands and releases use the same persistent Compose project.
set -euo pipefail
umask 077
root="$HOME/meterly"
settings="$root/shared/.env.prod.local"
project=meterly-prod

fail() { printf '%s\n' "$*" >&2; exit 1; }

check_docker() {
    local engine plugin owner missing=()
    if ! engine=$(docker info --format '{{.ServerVersion}}' 2>&1); then
        printf '%s\n' "$engine" >&2
        if [[ $engine == *'permission denied'* && $engine == *'/var/run/docker.sock'* ]]; then
            fail "Konto $(id -un) nie ma dostępu do Dockera. Sprawdź grupę docker (id -nG) i uprawnienia gniazda (ls -l /var/run/docker.sock). Po zmianie grup zaloguj się ponownie przez SSH."
        fi
        return 1
    fi
    printf 'Docker Engine %s\n' "$engine"
    for plugin in compose buildx; do
        docker "$plugin" version || missing+=("$plugin")
    done
    if (( ${#missing[@]} )); then
        printf 'Nie działają wtyczki Dockera: %s\n' "${missing[*]}" >&2
        owner=$(dpkg-query -S "$(command -v docker)" 2>/dev/null || true)
        case "$owner" in
            docker.io:*|docker-cli:*) fail 'Na Ubuntu z pakietami systemowymi użyj na serwerze: sudo apt-get install --no-remove docker-compose-v2 docker-buildx' ;;
            docker-ce-cli:*) fail 'Dla Docker CE użyj na serwerze: sudo apt-get install --no-remove docker-compose-plugin docker-buildx-plugin' ;;
            *) fail 'Zainstaluj Compose i Buildx z tego samego źródła co klient Docker.' ;;
        esac
    fi
}

compose() {
    local release=$1
    shift
    METERLY_RELEASE="${release##*/}" docker compose -p "$project" \
        --env-file "$settings" -f "$root/$release/compose.prod.yaml" "$@"
}

verify() {
    local release=$1 attempts=$2 domain path code
    domain=$(compose "$release" exec -T web printenv METERLY_SITE_ADDRESS)
    [[ $domain =~ ^[a-zA-Z0-9][a-zA-Z0-9.-]+$ ]] || fail 'Niepoprawna nazwa domeny.'
    compose "$release" exec -T app php bin/console dbal:run-sql 'SELECT 1' >/dev/null
    for path in login manifest.webmanifest sw.js; do
        # Test this host even when public DNS has a proxy or another server.
        code=$(curl --noproxy '*' --resolve "$domain:443:127.0.0.1" \
            --connect-timeout 4 --max-time 12 --retry "$attempts" --retry-delay 4 \
            --retry-all-errors --retry-max-time 120 --fail --silent --show-error \
            --output /dev/null --write-out '%{http_code}' "https://$domain/$path") || return 1
        printf 'HTTPS /%s → %s\n' "$path" "$code"
        [[ $code == 200 ]] || return 1
    done
}

backup() {
    local release=$1 folder
    mkdir -p backups
    folder=$(mktemp -d "backups/$(date -u +%Y%m%dT%H%M%SZ)-XXXXXXXX")
    compose "$release" exec -T db pg_dump -U meterly -Fc meterly > "$folder/db.dump.part"
    compose "$release" exec -T db pg_restore --list < "$folder/db.dump.part" > /dev/null
    mv "$folder/db.dump.part" "$folder/db.dump"
    if [[ $2 == full ]]; then
        compose "$release" exec -T app tar -czf - -C /app/var/meter-photos . > "$folder/photos.tar.gz.part"
        tar -tzf "$folder/photos.tar.gz.part" > /dev/null
        mv "$folder/photos.tar.gz.part" "$folder/photos.tar.gz"
    fi
    printf 'Kopia zapisana w %s/%s\n' "$root" "$folder"
}

main() {
    local action=${1:-} tool current previous pending active target existing
    if [[ $action == check ]]; then
        for tool in docker git ssh curl tar gzip flock diff mktemp id; do
            command -v "$tool" >/dev/null || fail "Brak narzędzia $tool"
        done
        check_docker
        df -h "$HOME"
        if [[ -f $settings ]]; then
            echo 'Ustawienia produkcyjne istnieją.'
        else
            echo 'Przed wdrożeniem użyj init.'
        fi
        return 0
    fi

    [[ -f $settings ]] || fail 'Brak ustawień. Najpierw wykonaj ./docker/deploy.sh init.'
    cd "$root"
    exec 9>deploy.lock
    flock -n 9 || fail 'Inne zadanie Meterly jest w toku.'

    current=$(readlink current || true)
    previous=$(readlink previous || true)
    pending=$(readlink pending || true)
    active=${pending:-$current}

    case "$action" in
        status)
            printf 'Ostatnia poprawna wersja: %s\nPoprzednia: %s\nNiedokończona: %s\n' \
                "${current:-brak}" "${previous:-brak}" "${pending:-brak}"
            [[ -n $active ]] || return 0
            compose "$active" ps -a
            verify "$active" 0
            return 0
            ;;
        backup)
            [[ -n $active ]] || fail 'Brak wdrożenia do skopiowania.'
            backup "$active" full
            return 0
            ;;
        deploy)
            [[ $2 =~ ^[0-9]{8}T[0-9]{6}Z-[0-9a-f]{12}-[a-zA-Z0-9]{8}$ ]] || fail 'Niepoprawny identyfikator wersji.'
            target="releases/$2"
            if [[ -z $active ]]; then
                # A separately installed Compose stack must not be silently adopted.
                existing=$(docker volume ls -q --filter "label=com.docker.compose.project=$project")
                [[ -z $existing ]] || fail "Istnieją wolumeny $project bez historii wdrożeń. Sprawdź dotychczasową instalację."
            fi
            compose "$target" config --quiet
            compose "$target" build
            ;;
        rollback)
            target=$previous
            if [[ -n $pending ]]; then target=$current; fi
            [[ -n $target && -f $target/compose.prod.yaml ]] || fail 'Brak poprzedniego poprawnego wdrożenia.'
            diff -qr "$active/migrations" "$target/migrations" ||
                fail 'Migracje różnią się. Wdróż poprawkę zgodną z bieżącym schematem. Baza pozostaje bez zmian.'
            ;;
        *) fail 'Nieznane polecenie serwera.' ;;
    esac

    # Build first. A failed build or backup leaves the live containers alone.
    if [[ -n $active ]]; then
        # A first installation can fail before Postgres has even started.
        # Bring it up on retry so that we can back up any partial migration.
        if [[ -z $current ]]; then
            compose "$active" up -d --no-build --wait --wait-timeout 90 db
        fi
        backup "$active" database
    fi
    printf 'Wdrażanie %s\n' "$target"
    ln -sfnT "$target" pending
    compose "$target" up -d --no-build --wait --wait-timeout 180
    verify "$target" 24
    if [[ -n $current && $target != "$current" ]]; then
        ln -sfnT "$current" previous
    fi
    ln -sfnT "$target" current
    unlink pending
    printf 'Działa %s\n' "$target"
}

# With bash -s over SSH the script itself arrives on stdin. Compose must not
# consume the remaining commands. pg_restore gets its own explicit input file.
main "$@" </dev/null

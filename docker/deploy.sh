#!/usr/bin/env bash
# Administrative commands, run locally with your own SSH identity.
set -euo pipefail
cd "$(dirname "$0")/.."

usage() {
    cat <<'HELP'
Użycie: ./docker/deploy.sh POLECENIE [alias-ssh]
        ./docker/deploy.sh github ŚCIEŻKA_DO_KLUCZA.pub [alias-ssh]
Domyślny alias SSH to meterly-ovh.

  check     sprawdź połączenie, Docker i narzędzia serwera
  init      utwórz prywatne ustawienia przy pierwszym wdrożeniu
  github    zainstaluj obsługę wdrożeń i ograniczony klucz GitHub Actions
  status    sprawdź wersję, kontenery i odpowiedź HTTPS
  backup    zapisz kopię bazy i zdjęć na serwerze
  rollback  przywróć poprzednie obrazy przy zgodnych migracjach

Wdrożenie uruchamia GitHub Actions po przejściu wszystkich testów na main.
HELP
}

action=${1:-help}
if [[ $action == github ]]; then
    public_key=${2:?Podaj plik .pub dedykowanego klucza GitHub Actions.}
    shift
fi
host=${2:-meterly-ovh}
if (( $# > 2 )) || [[ ! $host =~ ^[A-Za-z0-9][A-Za-z0-9_.-]*$ ]]; then
    usage >&2
    exit 2
fi

# Check the caller's terminal before redirecting stdin to a server script.
# OpenSSH can still ask for the local key passphrase via /dev/tty.
batch_mode=yes
if [[ -t 0 ]]; then
    batch_mode=no
fi

connect() {
    local terminal=$1
    shift
    ssh "$terminal" -o "BatchMode=$batch_mode" -o PreferredAuthentications=publickey \
        -o StrictHostKeyChecking=yes -o ForwardAgent=no \
        -o ClearAllForwardings=yes -o ConnectTimeout=12 \
        "$host" "$@"
}

case "$action" in
    help|-h|--help) usage ;;
    init)
        connect -T 'bash -s -- check' < docker/deploy-server.sh
        # The temporary path belongs to the remote account.
        # shellcheck disable=SC2016
        connect -T '
            set -eu
            umask 077
            mkdir -p ~/meterly/shared/docker
            cd ~/meterly/shared/docker
            temp=$(mktemp)
            cat > "$temp"
            mv -f "$temp" init-production.sh
        ' < docker/init-production.sh
        connect -t 'cd ~/meterly && flock -n deploy.lock bash shared/docker/init-production.sh'
        ;;
    github)
        origin=$(git remote get-url origin)
        if [[ ! $origin =~ ^(git@github\.com:|https://github\.com/|ssh://git@github\.com/)([a-zA-Z0-9_.-]+/[a-zA-Z0-9_.-]+)$ ]]; then
            echo 'Oczekiwano origin wskazującego na repozytorium github.com.' >&2
            exit 1
        fi
        repo=${BASH_REMATCH[2]%.git}
        [[ $public_key == *.pub ]] || { echo 'Podaj klucz publiczny .pub.' >&2; exit 1; }
        ssh-keygen -lf "$public_key" >/dev/null
        read -r type key _ < "$public_key"
        [[ $type == ssh-ed25519 && $key =~ ^[A-Za-z0-9+/]+=*$ ]] ||
            { echo 'Oczekiwano klucza publicznego Ed25519.' >&2; exit 1; }
        connect -T "
            set -eu
            umask 077
            cd ~/meterly || { echo 'Najpierw wykonaj init.' >&2; exit 1; }
            tmp=\$(mktemp shared/github-deploy.XXXXXXXX)
            trap 'rm -f -- \"\$tmp\"' EXIT
            cat > \"\$tmp\"
            flock -n deploy.lock bash \"\$tmp\" setup '$repo' '$key'
        " < docker/github-deploy.sh
        ;;
    check|status|backup|rollback)
        connect -T "bash -s -- $action" < docker/deploy-server.sh
        ;;
    *) usage >&2; exit 2 ;;
esac

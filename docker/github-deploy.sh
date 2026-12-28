#!/usr/bin/env bash
# Install once via the administrator's SSH connection. The Actions key can only
# request the exact current commit on main. It cannot supply shell code or URLs.
set -euo pipefail
umask 077
cd "$HOME/meterly"
export GIT_SSH_COMMAND='ssh -o BatchMode=yes -o StrictHostKeyChecking=yes -o ForwardAgent=no'
repo="$PWD/repository.git"

if [[ ${1:-} == setup ]]; then
    [[ -f shared/.env.prod.local ]] || { echo 'Najpierw wykonaj init.' >&2; exit 1; }
    url="git@github.com:$2.git"
    git ls-remote --exit-code "$url" refs/heads/main >/dev/null || {
        echo 'Nie można odczytać main. Sprawdź Deploy Key, dostęp SSH do GitHuba i nazwę gałęzi.' >&2
        exit 1
    }
    if [[ ! -d $repo ]]; then
        git init -q --bare "$repo"
        git -C "$repo" remote add origin "$url"
    fi
    if [[ $(git -C "$repo" remote get-url origin) != "$url" ]]; then
        echo 'Katalog wdrożeń należy do innego repozytorium.' >&2
        exit 1
    fi

    mkdir -p "$HOME/.ssh"
    keys="$HOME/.ssh/authorized_keys"
    line="restrict,command=\"/bin/bash ~/meterly/shared/github-deploy.sh\" ssh-ed25519 $3 meterly-actions"
    if [[ -f $keys ]] && grep -Fq " $3" "$keys" && ! grep -Fxq "$line" "$keys"; then
        echo 'Ten klucz ma już inne uprawnienia. Wygeneruj osobny klucz dla GitHub Actions.' >&2
        exit 1
    fi
    mv -f "$0" shared/github-deploy.sh
    if [[ ! -f $keys ]] || ! grep -Fxq "$line" "$keys"; then
        printf '\n%s\n' "$line" >> "$keys"
    fi
    echo 'Gotowe. Dostęp do main sprawdzony, klucz GitHub Actions skonfigurowany.'
    if [[ -r /etc/ssh/ssh_host_ed25519_key.pub ]]; then
        echo 'Wartość OVH_SSH_KNOWN_HOSTS z tego serwera:'
        awk 'NR == 1 {print "meterly-ovh", $1, $2}' /etc/ssh/ssh_host_ed25519_key.pub
    fi
    exit 0
fi

if [[ ! ${SSH_ORIGINAL_COMMAND:-} =~ ^deploy\ ([0-9a-f]{40})$ ]]; then
    echo 'Dozwolone jest wyłącznie wdrożenie wskazanego commita.' >&2
    exit 1
fi
commit=${BASH_REMATCH[1]}
exec 8>github.lock
flock -n 8 || { echo 'Trwa inne wdrożenie.' >&2; exit 1; }
git -C "$repo" fetch --quiet --depth=1 --no-tags origin refs/heads/main
if [[ $(git -C "$repo" rev-parse --verify FETCH_HEAD) != "$commit" ]]; then
    echo 'Gałąź main wskazuje już inny commit. Pominięto nieaktualne wdrożenie.' >&2
    exit 1
fi

# Export only the build inputs. The bare repository and secrets stay outside.
mkdir -p releases
id=$(mktemp -d "releases/$(date -u +%Y%m%dT%H%M%SZ)-${commit:0:12}-XXXXXXXX")
git -C "$repo" archive "$commit" -- \
    .dockerignore compose.prod.yaml composer.json composer.lock symfony.lock importmap.php \
    assets bin/console config migrations public src templates translations \
    docker/deploy-server.sh docker/php docker/caddy \
    docker/recognition-service/{.dockerignore,Dockerfile,requirements.txt,app} \
    ':(exclude)assets/vendor' ':(exclude)public/uploads' ':(exclude)public/assets' \
    ':(exclude)config/secrets' ':(exclude,glob)**/__pycache__/**' \
    ':(exclude,glob)**/.env*' ':(exclude,glob)**/*.xlsx' ':(exclude,glob)**/*.pyc' \
    ':(exclude,glob)**/*.pem' ':(exclude,glob)**/*.key' |
    (umask 022; tar -xf - -C "$id")
exec bash "$id/docker/deploy-server.sh" deploy "${id#releases/}"

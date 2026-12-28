#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."

if [[ -e .env.prod.local ]]; then
    echo "Plik .env.prod.local już istnieje. Zachowano dotychczasowe ustawienia." >&2
    exit 1
fi

IFS= read -rs -p "Nowe hasło produkcyjne konta tomek: " password
printf '\n'
IFS= read -rs -p "Powtórz hasło: " confirmation
printf '\n'
if [[ -z "$password" || "$password" != "$confirmation" ]]; then
    echo "Hasła muszą być niepuste i identyczne." >&2
    exit 1
fi

# Read the password from stdin. Compose treats a single-quoted hash literally.
settings=$(printf '%s' "$password" | docker run --rm -i --network none php:8.6.1-fpm-alpine php -r '
    $hash = password_hash(stream_get_contents(STDIN), PASSWORD_ARGON2ID);
    echo "METERLY_APP_SECRET=", bin2hex(random_bytes(32)), PHP_EOL;
    echo "METERLY_DB_PASSWORD=", bin2hex(random_bytes(32)), PHP_EOL;
    echo "METERLY_PASSWORD_HASH=", chr(39), $hash, chr(39), PHP_EOL;
')
unset password confirmation

umask 077
set -C
printf '%s\n' "$settings" > .env.prod.local
echo "Zapisano ustawienia w .env.prod.local."

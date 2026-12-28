#!/usr/bin/env bash
# Real Git repositories and release directories. Only the transport, Docker
# daemon and HTTPS endpoint are simulated. No live server or credentials.
set -euo pipefail
cd "$(dirname "$0")/../.."
work=$(mktemp -d)
trap 'rm -rf -- "$work"' EXIT
export HOME="$work/home" PATH="$work/bin:$PATH" GIT_CONFIG_NOSYSTEM=1
export FIXTURE="$work/fixture" LOG="$work/operations"
root="$HOME/meterly"
mkdir -p "$root/shared" "$work/bin" "$FIXTURE"
printf '%s\n' METERLY_APP_SECRET=ci METERLY_DB_PASSWORD=ci METERLY_PASSWORD_HASH=ci > "$root/shared/.env.prod.local"

# Build a synthetic commit, including data that must never reach the build.
mkdir -p "$FIXTURE"/{assets,bin,config,docker/{php,caddy,recognition-service/app},migrations,public/uploads,src,templates,translations}
cp docker/*.sh "$FIXTURE/docker/"
cp compose.prod.yaml .dockerignore "$FIXTURE/"
cd "$FIXTURE"
touch composer.json composer.lock symfony.lock importmap.php assets/app.js bin/console config/services.yaml \
    migrations/First.php public/index.php src/Kernel.php templates/base.html.twig translations/.gitignore \
    docker/php/Dockerfile docker/caddy/Caddyfile docker/recognition-service/{.dockerignore,Dockerfile,requirements.txt,app/main.py} \
    .env.prod.local public/uploads/private.jpg config/test.key config/.env.local assets/readings.xlsx
git init -qb main
git config user.name 'Meterly tests'
git config user.email tests@example.invalid
git remote add origin git@github.com:example/meterly.git
git add -f .
git commit -qm first
first=$(git rev-parse HEAD)
ssh-keygen -q -t ed25519 -N '' -f "$work/actions"

cat > "$work/bin/ssh" <<'SH'
#!/usr/bin/env bash
set -eu
if [[ -n ${EXPECT_BATCH_MODE:-} ]]; then
    [[ ! -t 0 && " $* " == *" -o BatchMode=$EXPECT_BATCH_MODE "* ]]
    [[ " $* " == *" -o PreferredAuthentications=publickey "* ]]
    [[ " $* " == *" -o StrictHostKeyChecking=yes "* ]]
    exit 0
fi
case "$*" in
    *"git-upload-pack 'example/meterly.git'") exec git-upload-pack "$FIXTURE" ;;
    *' test-ovh '*) cd "$HOME"; exec bash -c "${!#}" ;;
    *) exit 99 ;;
esac
SH
cat > "$work/bin/dpkg-query" <<'SH'
#!/usr/bin/env bash
set -eu
[[ $1 == -S && $2 == "$(command -v docker)" ]]
printf '%s: %s\n' "${TEST_DOCKER_PACKAGE:-docker.io}" "$2"
SH
cat > "$work/bin/docker" <<'SH'
#!/usr/bin/env bash
set -eu
case "$*" in
    'info --format '*)
        if [[ -f $HOME/deny-socket ]]; then
            echo 'permission denied while trying to connect to the docker API at unix:///var/run/docker.sock' >&2
            exit 1
        fi
        echo '29.0.0'
        exit 0
        ;;
    'compose version'|'buildx version')
        if [[ -f $HOME/missing-$1 ]]; then
            echo "docker: unknown command: docker $1" >&2
            exit 1
        fi
        echo "docker $1 test"
        exit 0
        ;;
esac
printf '%s\n' "$*" >> "$LOG"
[[ $1 == volume ]] && exit 0
[[ $1 == compose && $2 == -p && $3 == meterly-prod && $5 == "$HOME/meterly/shared/.env.prod.local" ]]
[[ $7 == "$HOME/meterly/releases/$METERLY_RELEASE/compose.prod.yaml" && -f $7 ]]
shift 7
case "$*" in
    'exec -T db pg_dump '*)
        [[ ! -e $HOME/break-dump && ! -e $HOME/db-not-started ]]
        # Compose forwards stdin to the container, even when called over SSH.
        cat >/dev/null
        printf 'database\n'
        ;;
    'exec -T db pg_restore --list') grep -qx database ;;
    'exec -T app tar '*) tar -czf - --files-from /dev/null ;;
    'exec -T web printenv METERLY_SITE_ADDRESS') echo meterly.site ;;
    'build') [[ ! -e $HOME/break-build ]] ;;
    'up -d --no-build --wait --wait-timeout 90 db') unlink "$HOME/db-not-started" ;;
    'up -d --no-build --wait --wait-timeout 180') [[ ! -e $HOME/db-not-started ]] ;;
    'config --quiet'|'exec -T app php bin/console dbal:run-sql SELECT 1'|'ps -a') ;;
    *) exit 98 ;;
esac
SH
cat > "$work/bin/curl" <<'SH'
#!/usr/bin/env bash
set -eu
[[ $* == *'--resolve meterly.site:443:127.0.0.1'* ]]
if [[ -f $HOME/break-https ]]; then echo 503; else echo 200; fi
SH
chmod +x "$work/bin/"*

# check redirects SSH stdin to the server script in both invocation modes.
EXPECT_BATCH_MODE=no script -qec 'bash docker/deploy.sh check test-ovh' /dev/null </dev/null
EXPECT_BATCH_MODE=yes bash docker/deploy.sh check test-ovh </dev/null

reject() {
    if "$@" > "$work/rejected" 2>&1; then
        echo 'A forbidden operation succeeded.' >&2
        exit 1
    fi
}
request() {
    SSH_ORIGINAL_COMMAND="$1" bash "$root/shared/github-deploy.sh"
}
admin() {
    bash docker/deploy.sh "$1" test-ovh
}

# A failed Docker check must identify the remote account and stop before init.
touch "$HOME/deny-socket"
reject admin check
grep -q 'permission denied.*docker.sock' "$work/rejected"
grep -Fq "$(id -un)" "$work/rejected"
grep -q 'grupę docker' "$work/rejected"
reject admin init
[[ ! -e $root/shared/docker/init-production.sh ]]
unlink "$HOME/deny-socket"

# Both plugins are required. The package names depend on the Docker CLI.
touch "$HOME/missing-compose" "$HOME/missing-buildx"
TEST_DOCKER_PACKAGE=docker-cli reject admin check
grep -q 'docker-compose-v2 docker-buildx$' "$work/rejected"
grep -q 'unknown command: docker buildx' "$work/rejected"
unlink "$HOME/missing-compose"
TEST_DOCKER_PACKAGE=docker-ce-cli reject admin check
grep -q 'docker-compose-plugin docker-buildx-plugin$' "$work/rejected"
TEST_DOCKER_PACKAGE=unknown reject admin check
if grep -q 'apt-get install' "$work/rejected"; then exit 1; fi
unlink "$HOME/missing-buildx"
admin check > "$work/check"
grep -Fxq 'Docker Engine 29.0.0' "$work/check"
grep -Fxq 'docker compose test' "$work/check"
grep -Fxq 'docker buildx test' "$work/check"

# One dedicated key, restricted to the installed command, even after re-setup.
bash docker/deploy.sh github "$work/actions.pub" test-ovh
bash docker/deploy.sh github "$work/actions.pub" test-ovh
[[ $(grep -c '^restrict,command=' "$HOME/.ssh/authorized_keys") == 1 ]]
reject request 'status'
reject request "deploy $first; echo unexpected"
reject request "deploy 0000000000000000000000000000000000000000"
[[ ! -e $root/current && ! -e $LOG ]]

touch "$HOME/db-not-started"
reject request "deploy $first"
[[ ! -e $root/current && -L $root/pending ]]
request "deploy $first"
[[ ! -e $HOME/db-not-started && ! -L $root/pending ]]
one=$(readlink "$root/current")
[[ $one == *"${first:0:12}"* && -f $root/current/public/index.php ]]
for path in .env.prod.local public/uploads config/test.key config/.env.local assets/readings.xlsx .git; do
    [[ ! -e $root/current/$path ]]
done
admin status
admin backup
test -n "$(find "$root/backups" -name photos.tar.gz -print -quit)"
reject admin rollback

git commit --allow-empty -qm second
second=$(git rev-parse HEAD)
reject request "deploy $first"
for failure in break-build break-dump; do
    touch "$HOME/$failure"
    reject request "deploy $second"
    [[ $(readlink "$root/current") == "$one" && ! -e $root/pending ]]
    unlink "$HOME/$failure"
done
[[ $(grep -c ' up -d .*180$' "$LOG") == 2 ]]

request "deploy $second"
[[ $(readlink "$root/previous") == "$one" ]]
admin rollback
[[ $(readlink "$root/current") == "$one" ]]

touch "$HOME/break-https"
reject request "deploy $second"
[[ $(readlink "$root/current") == "$one" && -L $root/pending ]]
unlink "$HOME/break-https"
admin rollback
[[ ! -L $root/pending && $(readlink "$root/current") == "$one" ]]

touch migrations/Second.php
git add migrations/Second.php
git commit -qm migration
request "deploy $(git rev-parse HEAD)"
reject admin rollback
grep -q 'Migracje różnią się' "$work/rejected"
echo 'Deployment tests passed.'

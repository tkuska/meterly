#!/bin/sh
set -eu

mkdir -p /app/public/uploads/meter-photos /app/var
chown -R www-data:www-data /app/public/uploads /app/var
chmod -R ug+rwX /app/public/uploads /app/var

exec "$@"

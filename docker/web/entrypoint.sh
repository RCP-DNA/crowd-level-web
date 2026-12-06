#!/bin/sh
set -eu

# Snapshot artifacts are regenerated from the database; nothing is committed.
for dir in /var/www/html/web/area-cameras/runtime /var/www/html/zone-board-prototype-runtime; do
  mkdir -p "$dir"
  chown -R www-data:www-data "$dir"
done

exec "$@"
